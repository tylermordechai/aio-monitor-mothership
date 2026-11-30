<?php

/**
 * Milestone 4 gate: the daily summaries match the detail (MS-DAT-03, M-031,
 * M-077). Works out every built day again from the agents' own records and
 * compares it with what is stored, row by row and column by column. Reads
 * only; prints progress (M-069).
 *
 *   sudo php tools/summary-check.php
 *
 * "frozen" days are those whose detail retention has dropped: nothing is left
 * to compare them with. RESULT: PASS when no row differs and no finished day
 * is missing its summary.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Aio\Config;
use Aio\Db;
use Aio\Jobs\SummaryCheck;

$config = Config::load();
$pdo = Db::connect($config->string('db', 'maint_cnf'), $config->string('db', 'name'));
$t0 = microtime(true);
echo "comparing every built day with the detail:\n";
$r = (new SummaryCheck($pdo))->run(gmdate('Y-m-d'), static function (string $line): void {
    echo $line, "\n";
});
printf(
    "compared %d summary days, %s rows, in %.0f s; %d differ, %d missing, %d frozen (detail dropped)\n",
    $r['days'],
    number_format($r['rows']),
    microtime(true) - $t0,
    $r['differ'],
    $r['missing'],
    $r['frozen'],
);
$byTable = $pdo->query('SELECT summary, COUNT(*) AS days, MIN(day) AS a, MAX(day) AS b, SUM(rows_written) AS n, SUM(detail_dropped_at IS NOT NULL) AS f FROM summary_days GROUP BY summary ORDER BY summary')->fetchAll();
foreach ($byTable as $s) {
    printf("  %-30s %3d days, %s to %s, %9s rows, %d frozen\n", $s['summary'], $s['days'], $s['a'], $s['b'], number_format((int) $s['n']), $s['f']);
}
$ok = $r['days'] > 0 && $r['differ'] === 0 && $r['missing'] === 0;
echo $ok ? "RESULT: PASS\n" : "RESULT: FAIL\n";
exit($ok ? 0 : 1);
