<?php

/**
 * The nightly job (milestone 4; MS-DAT-02, MS-DAT-03, MS-SEC-08, MS-SEC-09;
 * M-075 to M-079): summaries, then partitions, then retention. Runs from
 * aio-nightly.timer at 01:15 UTC (confirm) as root (to read maint.cnf),
 * database user aio_maint.
 *
 *   sudo systemctl start aio-nightly.service            # what the timer runs
 *   sudo php tools/jobs/nightly.php                     # the same, by hand, with progress
 *   sudo php tools/jobs/nightly.php --only=partitions   # or summaries, or retention
 *   sudo php tools/jobs/nightly.php --dry-run           # partitions and retention: what they would do
 *   sudo php tools/jobs/nightly.php --only=retention --keep-days=5 --yes-drop-data
 *
 * --keep-days is for the milestone 4 gate (M-075): this run keeps agent detail
 * only that many days. It is not stored, so the next run is normal again; the
 * minimum keep periods and the summaries are never shortened. DROPPED DATA IS
 * GONE (there are no backups before "ready to ship"), so it needs
 * --yes-drop-data, unless it is a --dry-run.
 *
 * If the last run was more than 45 days ago it stops: a wrong clock would drop
 * everything. After a real outage that long: --clock-ok.
 *
 * Each step has its own job_runs row. A step that fails doesn't stop the
 * others, and retention never drops a day whose summary isn't built.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Aio\Config;
use Aio\Db;
use Aio\Jobs\JobRun;
use Aio\Jobs\Partitions;
use Aio\Jobs\PartitionStore;
use Aio\Jobs\Retention;
use Aio\Jobs\Summaries;

$usage = "usage: sudo php tools/jobs/nightly.php [--only=summaries|partitions|retention] [--dry-run] [--keep-days=N --yes-drop-data] [--clock-ok]\n";
$o = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--(dry-run|yes-drop-data|clock-ok)$|^--(only|keep-days)=(.+)$/', $a, $m) !== 1) {
        fwrite(STDERR, "unknown option: $a\n$usage");
        exit(2);
    }
    $o[$m[1] !== '' ? $m[1] : $m[2]] = $m[3] ?? true;
}
$steps = ['summaries', 'partitions', 'retention'];
if (isset($o['only'])) {
    if (!in_array($o['only'], $steps, true)) {
        fwrite(STDERR, $usage);
        exit(2);
    }
    $steps = [$o['only']];
}
$dry = isset($o['dry-run']);
$keep = null;
if (isset($o['keep-days'])) {
    if (preg_match('/^[1-9][0-9]{0,2}$/', (string) $o['keep-days']) !== 1 || $steps !== ['retention'] || (!$dry && !isset($o['yes-drop-data']))) {
        fwrite(STDERR, "--keep-days=N needs --only=retention, and --yes-drop-data (the dropped data is gone) or --dry-run\n$usage");
        exit(2);
    }
    $keep = (int) $o['keep-days'];
}

$config = Config::load();
$pdo = Db::connect($config->string('db', 'maint_cnf'), $config->string('db', 'name'));
if ((int) $pdo->query("SELECT GET_LOCK('aio_nightly', 0)")->fetchColumn() !== 1) {
    fwrite(STDERR, "another nightly run is busy; nothing done\n");
    exit(1);
}
$last = $pdo->query("SELECT MAX(started_at) FROM job_runs WHERE job IN ('partitions', 'retention') AND status = 'ok'")->fetchColumn();
if (is_string($last) && !isset($o['clock-ok']) && strtotime($last . ' UTC') < time() - 45 * 86_400) {
    fwrite(STDERR, "the last good run was $last UTC, more than 45 days before this clock (" . gmdate('Y-m-d H:i') . " UTC); nothing done. If the clock is right, add --clock-ok\n");
    exit(1);
}
$store = new PartitionStore($pdo);
$say = static function (string $line): void {
    echo $line, "\n";
};
$today = gmdate('Y-m-d');
$allOk = true;
foreach ($steps as $step) {
    if ($dry && $step === 'summaries') {
        continue;
    }
    echo "$step" . ($dry ? ' (dry run, nothing changes)' : '') . ":\n";
    $t0 = microtime(true);
    $run = $dry ? null : JobRun::start($pdo, $step);
    try {
        $summaries = new Summaries($pdo);
        $r = match ($step) {
            'summaries' => $summaries->run($today, $say),
            'partitions' => (new Partitions($store))->run($today, $say, null, $dry),
            'retention' => (new Retention($pdo, $store, $summaries))->run($today, $say, $dry, $keep),
        };
        // A day that had to be held back is a problem to look at, not a success.
        $ok = $r['failed'] === [] && ($r['held'] ?? []) === [] && ($r['waiting'] ?? 0) === 0;
    } catch (\Throwable $e) {
        $r = ['failed' => [$step => $e->getMessage()]];
        $ok = false;
        $say('  FAILED: ' . $e->getMessage());
    }
    $r['seconds'] = round(microtime(true) - $t0, 1);
    if ($keep !== null) {
        $r['test_keep_days'] = $keep;
    }
    $run?->finish($ok, $r);
    $sum = [];
    foreach ($r as $k => $v) {
        $sum[] = $k . ' ' . (is_array($v) ? count($v) : $v);
    }
    echo '  ' . implode(', ', $sum) . ($ok ? ": ok\n" : ": NOT OK\n");
    $allOk = $allOk && $ok;
}
echo $allOk ? "RESULT: OK\n" : "RESULT: FAILED\n";
exit($allOk ? 0 : 1);
