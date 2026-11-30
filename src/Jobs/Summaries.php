<?php

declare(strict_types=1);

namespace Aio\Jobs;

use Aio\Util\Time;
use PDO;

/**
 * The daily_host_* summaries (MS-DAT-03, M-077), kept 2 years after the
 * detail is gone.
 *
 * One summary table for one day (UTC) is rebuilt whole in one transaction, so
 * its rows always equal a GROUP BY over the detail. A day is rebuilt whenever
 * detail has arrived for it since: summary_days keeps the newest batch of each
 * source table it was built from. Only finished days are built.
 *
 * A day whose detail retention has dropped is frozen: never rebuilt, since
 * what late lines leave behind would give a smaller summary. Retention asks
 * blockers() before it drops a day, and calls freeze().
 *
 * Flows come from flow_conn_hourly (M-054), so a day is built only when the
 * roll-up has taken every batch with flows of that day.
 */
final class Summaries
{
    /** Summary => the detail tables it needs; dropping any of them freezes the day. */
    public const SOURCES = [
        'daily_host_destinations' => ['net_flows', 'flow_conn_hourly'],
        'daily_host_traffic' => ['net_flows', 'flow_conn_hourly'],
        'daily_host_listeners' => ['snap_listeners', 'snap_udp_endpoints'],
        'daily_host_processes' => ['process_events'],
        'daily_host_executables' => ['executable_sightings'],
        'daily_host_inventory_changes' => ['inventory_changes'],
    ];

    /** Source table => its batch_pk key, for "the newest batch of this day". */
    private const BATCH_KEYS = [
        'net_flows' => 'ix_nf_batch',
        'snap_listeners' => 'ix_sl_batch',
        'snap_udp_endpoints' => 'ix_sue_batch',
        'process_events' => 'ix_pe_batch',
        'executable_sightings' => 'ix_exe_sight_batch',
        'inventory_changes' => 'ix_ic_batch',
    ];

    private ?int $settled = null;

    private bool $isolationSet = false;

    public function __construct(private readonly PDO $pdo, private readonly int $settleS = 90)
    {
    }

    /**
     * Builds every finished day that needs it, oldest first.
     *
     * @param callable(string): void $say
     * @param ?list<string> $only
     * @return array{built: int, rows: int, waiting: int, failed: array<string, string>}
     */
    public function run(string $today, callable $say, ?array $only = null): array
    {
        $built = 0;
        $rows = 0;
        $waiting = 0;
        $failed = [];
        $this->settled = null;
        foreach ($only ?? array_keys(self::SOURCES) as $summary) {
            $t0 = microtime(true);
            $said = $t0;
            $n = 0;
            $r = 0;
            foreach ($this->days($summary, $today) as $day) {
                try {
                    $mark = $this->needs($summary, $day);
                    if ($mark === null) {
                        continue;
                    }
                    if (!$this->rollupReady($summary, $mark)) {
                        $waiting++;
                        $say("  $summary $day: waits for the connections-per-hour job");
                        continue;
                    }
                    $r += $this->build($summary, $day, $mark);
                    $n++;
                } catch (\Throwable $e) {
                    $failed["$summary $day"] = $e->getMessage();
                    $say("  $summary $day: FAILED: " . $e->getMessage());
                }
                if (microtime(true) - $said >= 5) {           // M-069
                    $said = microtime(true);
                    $say(sprintf('  %-30s %d days so far, at %s (%.0f s)', $summary, $n, $day, $said - $t0));
                }
            }
            if ($n > 0) {
                $say(sprintf('  %-30s %d days, %d rows (%.1f s)', $summary, $n, $r, microtime(true) - $t0));
            }
            $built += $n;
            $rows += $r;
        }
        return ['built' => $built, 'rows' => $rows, 'waiting' => $waiting, 'failed' => $failed];
    }

    /**
     * The mark to build a day with, or null when it needs nothing: it is up to
     * date, frozen, or has no detail and never had a summary.
     */
    public function needs(string $summary, string $day): ?string
    {
        $s = $this->pdo->prepare('SELECT source_mark, detail_dropped_at FROM summary_days WHERE day = ? AND summary = ?');
        $s->execute([$day, $summary]);
        $row = $s->fetch();
        if (is_array($row) && $row['detail_dropped_at'] !== null) {
            return null;
        }
        $mark = $this->mark($summary, $day);
        if (!is_array($row)) {
            return $mark === '' ? null : $mark;
        }
        // "~": a batch was still settling when it was built, so build once more.
        return $row['source_mark'] === $mark && !str_ends_with($mark, '~') ? null : $mark;
    }

    /** Rebuilds one summary for one day; returns its rows. */
    public function build(string $summary, string $day, string $mark): int
    {
        $t0 = microtime(true);
        // The detail is read without locks, so ingest never waits for a summary.
        if (!$this->isolationSet) {
            $this->pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $this->isolationSet = true;
        }
        [$from, $to] = self::span($day);
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare("DELETE FROM `$summary` WHERE day = ?")->execute([$day]);
            $cols = SummarySql::columns($summary);
            $ins = $this->pdo->prepare(
                "INSERT INTO `$summary` (day, " . implode(', ', $cols) . ') SELECT ?, ' . implode(', ', $cols)
                . ' FROM (' . SummarySql::fromStored($summary) . ') q'
            );
            $args = [$day];
            for ($i = 0; $i < SummarySql::spans($summary); $i++) {
                array_push($args, $from, $to);
            }
            $ins->execute($args);
            if ($summary === 'daily_host_traffic') {
                $this->addGapSeconds($day);
            }
            $c = $this->pdo->prepare("SELECT COUNT(*) FROM `$summary` WHERE day = ?");
            $c->execute([$day]);
            $rows = (int) $c->fetchColumn();
            $this->pdo->prepare(
                'INSERT INTO summary_days (day, summary, built_at, source_mark, rows_written, build_ms) VALUES (?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE built_at = VALUES(built_at), source_mark = VALUES(source_mark),
                        rows_written = VALUES(rows_written), build_ms = VALUES(build_ms)'
            )->execute([$day, $summary, Time::nowDb(), $mark, $rows, (int) round((microtime(true) - $t0) * 1000)]);
            $this->pdo->commit();
            return $rows;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Why rows of $table before $bound may not be dropped yet (the guard, M-078):
     * the summaries that are not built, or not up to date.
     *
     * @return list<string> "daily_host_traffic 2026-11-25", ...
     */
    public function blockers(string $table, ?string $lower, string $bound): array
    {
        $out = [];
        foreach (self::SOURCES as $summary => $tables) {
            if (!in_array($table, $tables, true)) {
                continue;
            }
            $first = $this->firstDay($table);
            if ($first === null || strcmp($first, $bound) >= 0) {
                continue;
            }
            $day = $lower !== null && strcmp($lower, $first) > 0 ? $lower : $first;
            for (; strcmp($day, $bound) < 0; $day = PartitionPlan::add('day', $day, 1)) {
                if ($this->needs($summary, $day) !== null) {
                    $out[] = "$summary $day";
                }
            }
        }
        return $out;
    }

    /** @return list<string> finished days that need a build */
    public function unbuilt(string $summary, string $today): array
    {
        return array_values(array_filter($this->days($summary, $today), fn (string $d): bool => $this->needs($summary, $d) !== null));
    }

    /** The summaries built from $table are final for the days before $bound (called before the drop). */
    public function freeze(string $table, string $bound): void
    {
        foreach (self::SOURCES as $summary => $tables) {
            if (in_array($table, $tables, true)) {
                $this->pdo->prepare('UPDATE summary_days SET detail_dropped_at = ? WHERE summary = ? AND day < ? AND detail_dropped_at IS NULL')
                    ->execute([Time::nowDb(), $summary, $bound]);
            }
        }
    }

    /** @return array{0: string, 1: string} the day's start and the next day's */
    public static function span(string $day): array
    {
        return [$day . ' 00:00:00', PartitionPlan::add('day', $day, 1) . ' 00:00:00'];
    }

    /**
     * Seconds of [$from, $to) covered by at least one gap; overlapping gaps
     * count once. An open gap (end null) runs to the end of the day.
     *
     * @param list<array{0: float, 1: ?float}> $gaps start and end, epoch seconds
     */
    public static function gapSeconds(array $gaps, float $from, float $to): int
    {
        usort($gaps, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $total = 0.0;
        $upTo = $from;
        foreach ($gaps as [$start, $end]) {
            $s = max($start, $upTo);
            $e = min($end ?? $to, $to);
            if ($e > $s) {
                $total += $e - $s;
                $upTo = $e;
            }
        }
        return (int) round($total);
    }

    /** @return array<int, int> host_pk => seconds, for hosts with a gap that day */
    public function gapSecondsByHost(string $day): array
    {
        [$from, $to] = self::span($day);
        $s = $this->pdo->prepare(
            'SELECT host_pk, UNIX_TIMESTAMP(gap_start) AS s, UNIX_TIMESTAMP(gap_end) AS e FROM coverage_gaps
              WHERE gap_start < ? AND (gap_end IS NULL OR gap_end > ?)'
        );
        $s->execute([$to, $from]);
        $by = [];
        foreach ($s->fetchAll() as $r) {
            $by[(int) $r['host_pk']][] = [(float) $r['s'], $r['e'] === null ? null : (float) $r['e']];
        }
        $f = (float) strtotime($from . ' UTC');
        return array_map(static fn (array $g): int => self::gapSeconds($g, $f, $f + 86_400), $by);
    }

    private function addGapSeconds(string $day): void
    {
        $up = $this->pdo->prepare(
            'INSERT INTO daily_host_traffic (day, host_pk, flow_records, connections, distinct_remote_ips, coverage_gap_seconds)
             VALUES (?, ?, 0, 0, 0, ?) ON DUPLICATE KEY UPDATE coverage_gap_seconds = VALUES(coverage_gap_seconds)'
        );
        foreach ($this->gapSecondsByHost($day) as $host => $sec) {
            $up->execute([$day, $host, $sec]);
        }
    }

    /** @return list<string> the finished days from the oldest detail to yesterday */
    private function days(string $summary, string $today): array
    {
        $first = null;
        foreach (self::SOURCES[$summary] as $t) {
            $f = $this->firstDay($t);
            if ($f !== null && ($first === null || strcmp($f, $first) < 0)) {
                $first = $f;
            }
        }
        $out = [];
        for ($d = $first; $d !== null && strcmp($d, $today) < 0; $d = PartitionPlan::add('day', $d, 1)) {
            $out[] = $d;
        }
        return $out;
    }

    /** The day of the oldest row, read per host from the (host_pk, time) key. */
    private function firstDay(string $table): ?string
    {
        $col = $table === 'flow_conn_hourly' ? 'hour' : 'ts';
        $v = $this->pdo->query("SELECT MIN(m) FROM (SELECT MIN(`$col`) AS m FROM `$table` GROUP BY host_pk) q")->fetchColumn();
        return is_string($v) ? substr($v, 0, 10) : null;
    }

    /** "net_flows:812,coverage_gaps:790/2", or '' when the day has no detail. */
    private function mark(string $summary, string $day): string
    {
        [$from, $to] = self::span($day);
        $parts = [];
        $max = 0;
        foreach (self::SOURCES[$summary] as $t) {
            if (!isset(self::BATCH_KEYS[$t])) {
                continue;                       // flow_conn_hourly follows net_flows
            }
            $s = $this->pdo->prepare("SELECT batch_pk FROM `$t` FORCE INDEX (" . self::BATCH_KEYS[$t] . ') WHERE ts >= ? AND ts < ? ORDER BY batch_pk DESC LIMIT 1');
            $s->execute([$from, $to]);
            $b = $s->fetchColumn();
            if ($b !== false) {
                $parts[] = "$t:$b";
                $max = max($max, (int) $b);
            }
        }
        if ($summary === 'daily_host_traffic') {
            $s = $this->pdo->prepare('SELECT COUNT(*) AS n, MAX(batch_pk) AS b FROM coverage_gaps WHERE gap_start < ? AND (gap_end IS NULL OR gap_end > ?)');
            $s->execute([$to, $from]);
            $g = $s->fetch();
            if (is_array($g) && (int) $g['n'] > 0) {
                $parts[] = "coverage_gaps:{$g['b']}/{$g['n']}";
                $max = max($max, (int) $g['b']);
            }
        }
        // A slower batch with a lower number may still be on its way (as in FlowRollup).
        return implode(',', $parts) . ($max > $this->settledBatch() ? '~' : '');
    }

    private function settledBatch(): int
    {
        if ($this->settled === null) {
            // Nothing received lately: every batch there is has settled.
            $s = $this->pdo->prepare('SELECT MIN(id) FROM ingest_batches WHERE received_at >= UTC_TIMESTAMP(6) - INTERVAL ? SECOND');
            $s->bindValue(1, $this->settleS, PDO::PARAM_INT);
            $s->execute();
            $v = $s->fetchColumn();
            $this->settled = is_numeric($v) ? (int) $v - 1 : PHP_INT_MAX;
        }
        return $this->settled;
    }

    private function rollupReady(string $summary, string $mark): bool
    {
        if (!in_array('net_flows', self::SOURCES[$summary], true) || preg_match('/net_flows:(\d+)/', $mark, $m) !== 1) {
            return true;
        }
        return (new FlowRollup($this->pdo))->position() >= (int) $m[1];
    }
}
