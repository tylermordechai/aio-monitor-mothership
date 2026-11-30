<?php

/**
 * How long each table is kept (MS-DAT-02, MS-SEC-08, MS-SEC-09; M-078).
 *
 *   sudo php bin/retention.php list
 *   sudo php bin/retention.php set <table> <days>
 *
 * A change is used by the next nightly run and written to audit_log as
 * "cli:<your login>". Refused: the audit log under 730 days, command lines
 * over 30 days, a summary shorter than its detail. Shortening a period drops
 * the older data for good on the next run. Root, to read maint.cnf.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Aio\Config;
use Aio\Db;
use Aio\Jobs\PartitionStore;
use Aio\Jobs\Retention;
use Aio\Jobs\Summaries;

$usage = "usage: sudo php bin/retention.php list\n       sudo php bin/retention.php set <table> <days>\n";
$cmd = $argv[1] ?? '';
if (!($cmd === 'list' && $argc === 2) && !($cmd === 'set' && $argc === 4)) {
    fwrite(STDERR, $usage);
    exit(2);
}
$config = Config::load();
try {
    $pdo = Db::connect($config->string('db', 'maint_cnf'), $config->string('db', 'name'));
} catch (\Throwable $e) {
    fwrite(STDERR, "can't connect with " . $config->string('db', 'maint_cnf') . " (run with sudo)\n");
    exit(1);
}
$store = new PartitionStore($pdo);
if ($cmd === 'list') {
    $tables = $store->tables();
    printf("%-30s %6s  %-16s %-12s %s\n", 'table', 'days', 'how', 'kept from', 'note');
    foreach ($store->policies() as $t => $p) {
        $oldest = '-';
        foreach ($tables[$t]['partitions'] ?? [] as $x) {
            // The first partition's bound: rows before it are the oldest kept.
            $oldest = $x['bound'] === null ? '-' : 'before ' . $x['bound'];
            break;
        }
        $how = $p['method'] === 'drop_partition' ? 'by the ' . $p['unit'] : ($p['method'] === 'delete_rows' ? 'rows' : 'kept');
        printf("%-30s %6d  %-16s %-12s %s\n", $t, $p['keep_days'], $how, str_replace('before ', '', $oldest), (string) $p['note']);
    }
    exit(0);
}
if (preg_match('/^[0-9]{1,4}$/', (string) $argv[3]) !== 1) {
    fwrite(STDERR, "days is a whole number\n");
    exit(2);
}
$actor = 'cli:' . (getenv('SUDO_USER') ?: 'root');
try {
    $old = (new Retention($pdo, $store, new Summaries($pdo)))->setPolicy((string) $argv[2], (int) $argv[3], $actor);
    echo "{$argv[2]}: $old to {$argv[3]} days, from the next nightly run (01:15 UTC)\n";
} catch (\InvalidArgumentException $e) {
    fwrite(STDERR, 'refused: ' . $e->getMessage() . "; nothing changed\n");
    exit(1);
}
