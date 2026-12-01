<?php

/**
 * MPD-37 trial (milestone 4 step 7, M-075): how big net_flows would be
 * compressed, or with a slimmer row. Figures only: it copies simulated hosts'
 * rows from aio (read only) into tables in aio_test, measures them, and drops
 * them. Nothing in aio changes. Real hosts' rows are never copied. Needs
 * simulated agents with data (tools/dev-agents.php, tools/simulator).
 *
 *   sudo php tools/size-trial.php [--rows=300000]     # about 5 to 15 minutes
 *
 * The sizes are the .ibd files on disk after a flush: the allocated blocks
 * (what they really take; page compression punches holes) and the length.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Aio\Config;
use Aio\Db;
use Aio\Ingest\Schema\TableMap;

if (posix_geteuid() !== 0) {
    fwrite(STDERR, "run it with sudo (it reads the table files' sizes)\n");
    exit(2);
}
$want = 300_000;
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--rows=([1-9][0-9]{3,6})$/', $a, $m) !== 1) {
        fwrite(STDERR, "usage: sudo php tools/size-trial.php [--rows=N]   (1000 to 9999999)\n");
        exit(2);
    }
    $want = (int) $m[1];
}
$config = Config::load();
$src = Db::connect($config->string('db', 'maint_cnf'), $config->string('db', 'name'));
$dst = Db::connect('/etc/aio-mothership/db/test.cnf', 'aio_test');
$dir = trim((string) $dst->query('SELECT @@datadir')->fetchColumn());
$names = ['trial_now', 'trial_page', 'trial_row8', 'trial_slim', 'trial_slim_page', 'trial_slim_row8', 'trial_text'];
$drop = static function () use ($dst, $names): void {
    foreach ($names as $n) {
        $dst->exec("DROP TABLE IF EXISTS `$n`");
    }
};
$drop();
register_shutdown_function($drop);

// 1. The table as it is, without partitions (one file to measure).
$ddl = (string) $src->query('SHOW CREATE TABLE net_flows')->fetch(PDO::FETCH_NUM)[1];
$ddl = preg_replace('/\s*PARTITION BY .*$/s', '', $ddl);
$dst->exec(str_replace('CREATE TABLE `net_flows`', 'CREATE TABLE `trial_now`', (string) $ddl));
$cols = [];
foreach (TableMap::columns('net_flows') as $c => $d) {
    if (!$d['generated']) {
        $cols[] = "`$c`";
    }
}
$list = implode(', ', $cols);
echo "copying $want rows of net_flows from aio to aio_test:\n";
$agents = $src->query("SELECT a.id, h.hostname FROM agents a JOIN hosts h ON h.id = a.host_pk JOIN host_groups g ON g.id = h.group_id WHERE g.name = 'simulator' ORDER BY a.id")->fetchAll(PDO::FETCH_KEY_PAIR);
if ($agents === []) {
    fwrite(STDERR, "no simulated agent; run tools/dev-agents.php create and the simulator first\n");
    exit(1);
}
$src->setAttribute(\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY, false);
$each = (int) ceil($want / count($agents));
$n = 0;
$t0 = $said = microtime(true);
$row = '(' . implode(', ', array_fill(0, count($cols), '?')) . ')';
$buf = [];
$flush = static function () use (&$buf, $dst, $list, $row): void {
    if ($buf === []) {
        return;
    }
    static $cache = [];
    $k = count($buf);
    $cache[$k] ??= $dst->prepare("INSERT INTO trial_now ($list) VALUES " . implode(', ', array_fill(0, $k, $row)));
    $cache[$k]->execute(array_merge(...$buf));
    $buf = [];
};
$dst->beginTransaction();
foreach ($agents as $agentPk => $hostname) {
    $q = $src->query("SELECT $list FROM net_flows WHERE agent_pk = " . (int) $agentPk . " ORDER BY seq LIMIT $each");
    $of = 0;
    while (($r = $q->fetch(PDO::FETCH_NUM)) !== false) {
        $buf[] = $r;
        $n++;
        $of++;
        if (count($buf) === 500) {
            $flush();
        }
        if ($n % 20_000 === 0) {
            $dst->commit();
            $dst->beginTransaction();
            if (microtime(true) - $said >= 5) {
                $said = microtime(true);
                printf("  %s rows (%.0f s)\n", number_format($n), $said - $t0);
            }
        }
    }
    $q->closeCursor();
    printf("  %s: %s rows\n", $hostname, number_format($of));
}
$flush();
$dst->commit();
if ($n < 1000) {
    fwrite(STDERR, "only $n rows in net_flows; load simulator data first\n");
    exit(1);
}
printf("  %s rows in %.0f s\n\n", number_format($n), microtime(true) - $t0);

$size = static function (string $t) use ($dst, $dir, $n): array {
    // Written out, so the file on disk is complete.
    exec('mariadb -e ' . escapeshellarg("FLUSH TABLES aio_test.$t FOR EXPORT; UNLOCK TABLES") . ' 2>&1', $out, $rc);
    clearstatcache();
    $s = @stat("$dir/aio_test/$t.ibd");
    if ($rc !== 0 || $s === false) {
        throw new \RuntimeException("can't measure $t: " . implode(' ', $out));
    }
    $x = $dst->query("SELECT DATA_LENGTH AS d, INDEX_LENGTH AS i FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'aio_test' AND TABLE_NAME = '$t'")->fetch();
    return ['alloc' => $s['blocks'] * 512, 'len' => $s['size'], 'data' => (int) $x['d'], 'index' => (int) $x['i'], 'per_row' => $s['blocks'] * 512 / $n];
};
// The host page's question: a host's connections over a range.
$host = (int) $dst->query('SELECT host_pk FROM trial_now LIMIT 1')->fetchColumn();
$speed = static function (string $t, string $group) use ($dst, $host): float {
    $best = INF;
    for ($i = 0; $i < 3; $i++) {
        $a = microtime(true);
        $dst->query("SELECT SUM(x) FROM (SELECT COUNT(*) AS x FROM `$t` WHERE host_pk = $host GROUP BY $group) q")->fetchColumn();
        $best = min($best, microtime(true) - $a);
    }
    return 1000 * $best;
};
$results = [];
// How many pages InnoDB has page-compressed so far: 0 more for a table that asked for it means it did nothing.
$compressed = static fn (): int => (int) ($dst->query("SHOW GLOBAL STATUS LIKE 'Innodb_num_pages_page_compressed'")->fetch(PDO::FETCH_NUM)[1] ?? -1);
$step = static function (string $label, string $t, callable $make, string $group) use (&$results, $size, $speed, $compressed, $dst): void {
    echo "$label ...\n";
    $a = microtime(true);
    $c0 = $compressed();
    try {
        $make();
        $sec = microtime(true) - $a;
        $dst->query("ANALYZE TABLE `$t`")->fetchAll();
        $results[$label] = $size($t) + ['seconds' => $sec, 'ms' => $speed($t, $group)];
        $results[$label]['pages'] = $compressed() - $c0;
    } catch (\Throwable $e) {
        echo '  not possible here: ' . $e->getMessage() . "\n";
    }
};
$copy = static function (string $t, string $options) use ($dst, $list): \Closure {
    return static function () use ($t, $options, $dst, $list): void {
        // The option goes in the CREATE: a first version set it with ALTER on a
        // copy, and page compression then showed no effect at all (M-080).
        $now = (string) $dst->query('SHOW CREATE TABLE trial_now')->fetch(PDO::FETCH_NUM)[1];
        $dst->exec(str_replace('CREATE TABLE `trial_now`', "CREATE TABLE `$t`", $now) . " $options");
        $dst->exec("INSERT INTO `$t` ($list) SELECT $list FROM trial_now");
    };
};
$step('now (as in aio)', 'trial_now', static function (): void {
}, 'flow_key');
$step('page compression', 'trial_page', $copy('trial_page', 'PAGE_COMPRESSED=1'), 'flow_key');
$step('row format COMPRESSED, 8 KB', 'trial_row8', $copy('trial_row8', 'ROW_FORMAT=COMPRESSED KEY_BLOCK_SIZE=8'), 'flow_key');

// 2. A slimmer row: the repeated strings once in a table of texts, the addresses
//    only in binary, proto, family and direction as numbers. The same keys.
$texts = ['process_name', 'exe', 'user', 'user_source', 'direction_source', 'attribution_error', 'services', 'local_addr', 'remote_addr', 'proto', 'family', 'direction', 'extra'];
$dst->exec('CREATE TABLE trial_text (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, h BINARY(16) NOT NULL, t TEXT NOT NULL, UNIQUE KEY (h)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
foreach ($texts as $c) {
    $dst->exec("INSERT IGNORE INTO trial_text (h, t) SELECT DISTINCT UNHEX(MD5(`$c`)), `$c` FROM trial_now WHERE `$c` IS NOT NULL");
}
$slimCols = [];
$sel = [];
foreach (TableMap::columns('net_flows') as $c => $d) {
    if ($c === 'flow_key') {
        $slimCols[] = 'flow_key BINARY(16) NOT NULL';
        $sel[] = 'n.flow_key';
    } elseif (in_array($c, $texts, true)) {
        $slimCols[] = "`{$c}_id` INT UNSIGNED NULL";
        $sel[] = "(SELECT id FROM trial_text x WHERE x.h = UNHEX(MD5(n.`$c`)))";
    } elseif (!$d['generated']) {
        $type = match (true) {
            str_contains($c, '_ip') => 'VARBINARY(16) NULL',
            in_array($d['type'], ['datetime', 'timestamp'], true) => 'DATETIME(6) ' . ($d['nullable'] ? 'NULL' : 'NOT NULL'),
            $c === 'closed' => 'TINYINT NULL',
            in_array($c, ['seq', 'batch_pk', 'bytes_sent', 'bytes_recv', 'packets_sent', 'packets_recv'], true) => 'BIGINT UNSIGNED ' . ($d['nullable'] ? 'NULL' : 'NOT NULL'),
            str_contains($c, '_port') => 'SMALLINT UNSIGNED NOT NULL',
            default => 'INT UNSIGNED ' . ($d['nullable'] ? 'NULL' : 'NOT NULL'),
        };
        $slimCols[] = "`$c` $type";
        $sel[] = "n.`$c`";
    }
}
$slim = 'CREATE TABLE `%s` (' . implode(', ', $slimCols) . ', PRIMARY KEY (agent_pk, seq, ts), KEY (host_pk, ts), KEY (remote_ip, ts), KEY (host_pk, local_port, ts), KEY (host_pk, process_name_id, ts), KEY (host_pk, flow_key, first_seen), KEY (batch_pk)) ENGINE=InnoDB %s';
$step('slimmer row', 'trial_slim', static function () use ($dst, $slim, $sel): void {
    $dst->exec(sprintf($slim, 'trial_slim', ''));
    $dst->exec('INSERT INTO trial_slim SELECT ' . implode(', ', $sel) . ' FROM trial_now n');
}, 'flow_key');
foreach (['trial_slim_page' => ['slimmer row, page compression', 'PAGE_COMPRESSED=1'], 'trial_slim_row8' => ['slimmer row, COMPRESSED, 8 KB', 'ROW_FORMAT=COMPRESSED KEY_BLOCK_SIZE=8']] as $t => [$label, $opt]) {
    $step($label, $t, static function () use ($dst, $t, $slim, $opt): void {
        $dst->exec(sprintf($slim, $t, $opt));
        $dst->exec("INSERT INTO `$t` SELECT * FROM trial_slim");
    }, 'flow_key');
}
$textSize = $size('trial_text');

$base = $results['now (as in aio)']['per_row'] ?? 0;
printf("\n%-34s %10s %10s %10s %8s %10s %9s %12s\n", 'net_flows, ' . number_format($n) . ' rows', 'on disk MB', 'length MB', 'bytes/row', 'of now', 'copy s', 'query ms', 'pages compr.');
foreach ($results as $label => $r) {
    printf("%-34s %10.1f %10.1f %10.0f %7.0f%% %10.1f %9.0f %12s\n", $label, $r['alloc'] / 1e6, $r['len'] / 1e6, $r['per_row'], $base > 0 ? 100 * $r['per_row'] / $base : 0, $r['seconds'], $r['ms'], number_format($r['pages']));
}
printf("the texts of the slimmer row: %.1f MB, %s texts (not in its figures; shared by all rows)\n", $textSize['alloc'] / 1e6, number_format((int) $dst->query('SELECT COUNT(*) FROM trial_text')->fetchColumn()));
echo "Simulator data repeats more than real hosts do, so real savings will be smaller. Copy s is the whole copy into that table. Both times are with a warm cache, so they say little about the hard disks.\n";
echo "Nothing changed in aio; the trial tables are dropped.\n";
