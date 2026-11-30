<?php

/**
 * The health checks (MS-OPS-05, MS-OPS-06, M-079): every minute from
 * aio-health.timer, as root (maint.cnf and the server certificates' directory
 * are root's), database user aio_maint.
 *
 *   sudo systemctl start aio-health.service     # what the timer runs
 *   sudo php tools/jobs/health.php              # the same, and prints every check
 *
 * Results go to health_checks and alerts, and the names and states alone (no
 * messages) to a public state file, which health.php shows without signing in
 * and without the database. Exit 0 unless the job itself couldn't run.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Aio\Config;
use Aio\Db;
use Aio\Health\HealthChecks;
use Aio\Health\HealthStore;
use Aio\Util\Time;

$config = Config::load();
$pdo = null;
$error = null;
try {
    $pdo = Db::connect($config->string('db', 'maint_cnf'), $config->string('db', 'name'));
    // tools/health-gate.php holds this lock while it makes checks fail on purpose.
    if ((int) $pdo->query("SELECT GET_LOCK('aio_health', 0)")->fetchColumn() !== 1) {
        echo "another health run is busy; nothing done\n";
        exit(0);
    }
} catch (\Throwable $e) {
    $error = $e->getMessage();
    error_log('aio health: the database does not answer');
}
$now = time();
$results = (new HealthChecks($config))->run($pdo, $error, $now);
$ch = ['opened' => [], 'closed' => []];
if ($pdo !== null) {
    $ch = (new HealthStore($pdo))->save($results, Time::nowDb());
}
$file = $config->string('health', 'state_file');
$tmp = $file . '.tmp';
$state = ['checked_at' => gmdate('Y-m-d H:i:s', $now), 'checks' => array_map(static fn (array $r): string => $r['state'], $results)];
if (@file_put_contents($tmp, json_encode($state) . "\n") === false || !chmod($tmp, 0644) || !rename($tmp, $file)) {
    fwrite(STDERR, "can't write $file\n");
    exit(1);
}
foreach ($results as $name => $r) {
    if (posix_isatty(STDOUT) || $r['state'] === 'fail') {
        printf("%-4s  %-18s %s\n", strtoupper($r['state']), $name, $r['message']);
    }
}
foreach ($ch as $what => $names) {
    if ($names !== []) {
        echo "alerts $what: " . implode(', ', $names) . "\n";
    }
}
