<?php

/**
 * Milestone 4 gate: each health check fires and clears (MS-OPS-05, MS-OPS-06,
 * M-031, M-079), on the live database.
 *
 *   sudo php tools/health-gate.php        # about a minute
 *
 * For each check it makes the condition, runs the checks, and looks for the
 * state and its open alert; then it undoes the condition and looks for "ok"
 * and the closed alert. What can't be made for real (a full disk, a clock a
 * day on, a certificate near its end) is made with a setting for this run
 * only. The rows it adds for a simulated agent are marked and removed again,
 * also when it stops early. The minute timer waits meanwhile (a lock).
 * Needs a simulated agent (tools/dev-agents.php create).
 */

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Aio\Config;
use Aio\Db;
use Aio\Health\HealthChecks;
use Aio\Health\HealthStore;
use Aio\Util\Time;

if (posix_geteuid() !== 0) {
    fwrite(STDERR, "run it with sudo\n");
    exit(2);
}
$ini = is_readable(Config::DEFAULT_PATH) ? (parse_ini_file(Config::DEFAULT_PATH, true, INI_SCANNER_TYPED) ?: []) : [];
$config = Config::fromArray($ini);
$pdo = Db::connect($config->string('db', 'maint_cnf'), $config->string('db', 'name'));
$agent = (int) $pdo->query("SELECT a.id FROM agents a JOIN hosts h ON h.id = a.host_pk JOIN host_groups g ON g.id = h.group_id WHERE g.name = 'simulator' AND a.status = 'active' ORDER BY a.id LIMIT 1")->fetchColumn();
if ($agent === 0) {
    fwrite(STDERR, "no active simulated agent; run: sudo php tools/dev-agents.php create 4\n");
    exit(2);
}
if ((int) $pdo->query("SELECT GET_LOCK('aio_health', 90)")->fetchColumn() !== 1) {
    fwrite(STDERR, "the health job is busy; try again\n");
    exit(1);
}
$store = new HealthStore($pdo);
$work = sys_get_temp_dir() . '/aio-health-gate-' . getmypid();
mkdir($work, 0700);

const MARK = 'health-gate';
$clean = static function () use ($pdo, $agent, $work): void {
    $pdo->prepare('DELETE FROM ingest_batches WHERE agent_pk = ? AND batch_id = ?')->execute([$agent, MARK]);
    $pdo->prepare("DELETE FROM agent_heartbeats WHERE agent_pk = ? AND JSON_VALUE(body, '$.health_gate') = 'yes'")->execute([$agent]);
    $pdo->prepare('DELETE FROM quarantine WHERE agent_pk = ? AND reason = ?')->execute([$agent, MARK]);
    $pdo->exec("DELETE FROM job_runs WHERE JSON_VALUE(details, '$.health_gate') = 'yes'");
    foreach (glob("$work/*") ?: [] as $f) {
        unlink($f);
    }
};
register_shutdown_function(static function () use ($clean, $work): void {
    $clean();
    @rmdir($work);
});

$with = static fn (array $over): Config => Config::fromArray(array_replace_recursive($ini, $over));
$measure = static function (array $over) use ($with, $pdo, $store): array {
    $r = (new HealthChecks($with($over)))->run($pdo, null, time());
    $store->save($r, Time::nowDb());
    return $r;
};
$pass = 0;
$fail = 0;
$say = static function (bool $ok, string $what) use (&$pass, &$fail): void {
    echo $ok ? "PASS: $what\n" : "FAIL: $what\n";
    $ok ? $pass++ : $fail++;
};

/**
 * @param string $check the health check
 * @param string $want the state it must reach
 * @param array<string, array<string, mixed>> $base settings for both runs
 * @param array<string, array<string, mixed>> $over extra settings while it must fire
 */
$try = static function (string $check, string $how, string $want, array $base, array $over, ?callable $make = null, ?callable $undo = null) use ($measure, $store, $say): void {
    $before = $measure($base)[$check];
    if ($before['state'] !== 'ok') {
        $say(false, "$check: must start ok, but is {$before['state']}: {$before['message']}");
        return;
    }
    $make !== null && $make();
    $r = $measure(array_replace_recursive($base, $over))[$check];
    $alert = $store->openAlert($check);
    $say($r['state'] === $want && $alert !== null, "$check fires ($how): {$r['state']}" . ($alert !== null ? ", alert $alert open" : ', no alert') . ": {$r['message']}");
    $undo !== null && $undo();
    $r = $measure($base)[$check];
    $say($r['state'] === 'ok' && $store->openAlert($check) === null, "$check clears: {$r['state']}, its alert " . ($store->openAlert($check) === null ? 'closed' : 'STILL OPEN') . ": {$r['message']}");
};

$try('disk', 'threshold above what is free', 'warn', [], ['health' => ['disk_warn_free_percent' => 101]]);

// The database: wrong credentials. Nothing can be stored then, so only the result counts.
file_put_contents("$work/bad.cnf", "[client]\nuser=aio_nobody\npassword=wrong\nsocket=" . (Db::readCnf($config->string('db', 'maint_cnf'))['socket'] ?? '/run/mysqld/mysqld.sock') . "\n");
$err = null;
try {
    Db::connect("$work/bad.cnf", $config->string('db', 'name'));
} catch (\Throwable $e) {
    $err = $e->getMessage();
}
$r = (new HealthChecks($config))->run(null, $err, time());
$say($err !== null && $r['database']['state'] === 'fail' && isset($r['disk'], $r['certificates']) && !isset($r['quarantine']), 'database fires (wrong credentials), and the checks that need no database still run');
$say($measure([])['database']['state'] === 'ok', 'database clears');

$quiet = ['health' => ['ingest_quiet_s' => 3]];
$try('ingest_rate', 'heartbeats, and no batch stored in 3 s', 'fail', $quiet, [], static function () use ($pdo, $agent): void {
    sleep(4);
    $s = $pdo->prepare("INSERT INTO agent_heartbeats (agent_pk, received_at, body) VALUES (?, UTC_TIMESTAMP(6) + INTERVAL ? MICROSECOND, '{\"health_gate\":\"yes\"}')");
    for ($i = 0; $i < 6; $i++) {
        $s->execute([$agent, $i]);
    }
}, $clean);

$errs = ['health' => ['ingest_error_window_s' => 5]];
$try('ingest_errors', '30 requests answered 400', 'warn', $errs, [], static function () use ($pdo, $agent): void {
    $s = $pdo->prepare("INSERT INTO ingest_batches (received_at, agent_pk, batch_id, http_status, error_code, bytes_compressed, duration_ms) VALUES (UTC_TIMESTAMP(6), ?, ?, 400, 'bad_gzip', 1, 1)");
    for ($i = 0; $i < 30; $i++) {
        $s->execute([$agent, MARK]);
    }
}, $clean);

$quar = ['health' => ['quarantine_window_s' => 5]];
$try('quarantine', 'a quarantined line', 'warn', $quar, [], static function () use ($pdo, $agent): void {
    $pdo->prepare("INSERT INTO quarantine (received_day, received_at, agent_pk, batch_pk, reason, line_sha256, line_bytes, line) VALUES (UTC_DATE(), UTC_TIMESTAMP(6), ?, 0, ?, ?, 1, 'x')")
        ->execute([$agent, MARK, random_bytes(32)]);
}, $clean);

foreach (['summaries', 'partitions', 'retention'] as $job) {
    $try("job_$job", 'last success too long ago', 'fail', [], ['health' => ['nightly_max_age_s' => -1]]);
}
$try('job_summaries', 'the last run failed', 'fail', [], [], static function () use ($pdo): void {
    $pdo->prepare("INSERT INTO job_runs (job, started_at, finished_at, status, details) VALUES ('summaries', ?, ?, 'failed', '{\"health_gate\":\"yes\"}')")->execute([Time::nowDb(), Time::nowDb()]);
}, $clean);
$try('job_flow_rollup', 'last run too long ago', 'fail', [], ['health' => ['rollup_max_age_s' => -1]]);
$try('partitions_ahead', '8 days wanted', 'warn', [], ['health' => ['partitions_warn_below' => 8]]);

// A real certificate that ends in 10 days.
$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
$x = openssl_csr_sign(openssl_csr_new(['commonName' => 'health-gate'], $key, ['digest_alg' => 'sha256']), null, $key, 10, ['digest_alg' => 'sha256']);
openssl_x509_export_to_file($x, "$work/soon.crt");
$try('certificates', 'one ends in 10 days', 'warn', [], ['health' => ['cert_files' => ['a test certificate' => "$work/soon.crt"]]]);

file_put_contents("$work/crl.json", json_encode(['built_at' => '2026-01-01 00:00:00', 'next_update' => '2026-01-31 00:00:00', 'entries' => 1]));
$try('crl', 'expired', 'fail', [], ['crl' => ['state_file' => "$work/crl.json"]]);

$flag = ['health' => ['reboot_file' => "$work/reboot-required"]];
$try('reboot', 'the flag file', 'warn', $flag, [], static function () use ($work): void {
    touch("$work/reboot-required");
}, static function () use ($work): void {
    unlink("$work/reboot-required");
});

$clean();
$now = $measure([]);
echo "\nThe checks now, with the normal settings:\n";
foreach ($now as $name => $r) {
    printf("  %-4s  %-18s %s\n", strtoupper($r['state']), $name, $r['message']);
}
echo "\nSummary: $pass passed, $fail failed\n" . ($fail === 0 ? "RESULT: PASS\n" : "RESULT: FAIL\n");
exit($fail === 0 ? 0 : 1);
