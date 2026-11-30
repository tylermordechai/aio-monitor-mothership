<?php

declare(strict_types=1);

namespace Aio\Jobs;

use PDO;

/**
 * The milestone 4 gate's "summaries match detail" (MS-DAT-03, M-031, M-077):
 * works every built day out again from the agents' records and compares it
 * row by row, every column, with what is stored. Reads only.
 */
final class SummaryCheck
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param callable(string): void $say one line per summary and day that differs
     * @return array{days: int, rows: int, differ: int, frozen: int, missing: int}
     *   days compared; missing: days with detail but no up-to-date summary
     */
    public function run(string $today, callable $say): array
    {
        $this->pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $out = ['days' => 0, 'rows' => 0, 'differ' => 0, 'frozen' => 0, 'missing' => 0];
        $sum = new Summaries($this->pdo);
        $s = $this->pdo->prepare('SELECT day, summary, rows_written, detail_dropped_at FROM summary_days WHERE day < ? ORDER BY summary, day');
        $s->execute([$today]);
        $said = microtime(true);
        foreach ($s->fetchAll() as $r) {
            $day = (string) $r['day'];
            $summary = (string) $r['summary'];
            if (!isset(Summaries::SOURCES[$summary])) {
                continue;
            }
            if ($r['detail_dropped_at'] !== null) {
                $out['frozen']++;
                continue;
            }
            $d = $this->compare($summary, $day, $sum);
            $out['days']++;
            $out['rows'] += $d['rows'];
            if ($d['differ'] > 0) {
                $out['differ']++;
                $say("  $summary $day: {$d['differ']} rows differ from the detail");
            }
            if (microtime(true) - $said >= 5) {               // M-069
                $said = microtime(true);
                $say("  ... {$out['days']} compared, at $summary $day");
            }
        }
        // Days with detail that nobody summarized would otherwise pass unseen.
        foreach (array_keys(Summaries::SOURCES) as $summary) {
            foreach ($sum->unbuilt($summary, $today) as $day) {
                $out['missing']++;
                $say("  $summary $day: not built, or older than its detail");
            }
        }
        return $out;
    }

    /** @return array{rows: int, differ: int} differ: rows on one side only; $hostPk limits it to one host */
    public function compare(string $summary, string $day, Summaries $sum, ?int $hostPk = null): array
    {
        [$from, $to] = Summaries::span($day);
        $cols = SummarySql::columns($summary);
        $list = implode(', ', $cols);
        $args = [];
        for ($i = 0; $i < SummarySql::spans($summary); $i++) {
            array_push($args, $from, $to);
        }
        $host = $hostPk === null ? '' : ' AND host_pk = ' . $hostPk;
        $detail = 'SELECT ' . $list . ' FROM (' . SummarySql::fromDetail($summary) . ') q WHERE 1 = 1' . $host;
        // A host with a coverage gap but no flows has a traffic row of zeros.
        $stored = "SELECT $list FROM `$summary` WHERE day = ?" . ($summary === 'daily_host_traffic' ? ' AND flow_records > 0' : '') . $host;
        $n = 0;
        foreach ([["($detail) EXCEPT ($stored)", array_merge($args, [$day])], ["($stored) EXCEPT ($detail)", array_merge([$day], $args)]] as [$sql, $a]) {
            $q = $this->pdo->prepare("SELECT COUNT(*) FROM ($sql) d");
            $q->execute($a);
            $n += (int) $q->fetchColumn();
        }
        if ($summary === 'daily_host_traffic') {
            $q = $this->pdo->prepare('SELECT host_pk, coverage_gap_seconds FROM daily_host_traffic WHERE day = ? AND coverage_gap_seconds > 0' . $host);
            $q->execute([$day]);
            $have = [];
            foreach ($q->fetchAll() as $r) {
                $have[(int) $r['host_pk']] = (int) $r['coverage_gap_seconds'];
            }
            $want = array_filter($sum->gapSecondsByHost($day));
            if ($hostPk !== null) {
                $want = array_intersect_key($want, [$hostPk => 1]);
            }
            ksort($have);
            ksort($want);
            $n += $have === $want ? 0 : 1;
        }
        $c = $this->pdo->prepare("SELECT COUNT(*) FROM `$summary` WHERE day = ?$host");
        $c->execute([$day]);
        return ['rows' => (int) $c->fetchColumn(), 'differ' => $n];
    }
}
