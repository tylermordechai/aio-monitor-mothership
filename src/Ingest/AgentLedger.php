<?php

declare(strict_types=1);

namespace Aio\Ingest;

use Aio\Ingest\Schema\TableMap;
use PDO;

/**
 * What the mothership holds for one agent, for `bin/agent.php show` and the
 * real-agent mode of `tools/reconcile.php` (MS-ING-03, MS-ING-04, M-072;
 * asked by the agent's 5c live gate). Read as aio_maint (M-036).
 *
 * - totals(): the agent's own counters (max_seq_held, the last heartbeat's
 *   queue figures) and, from ingest_batches, the requests and the lines
 *   stored, duplicate and quarantined, as the answers reported them.
 * - seqs(): which seqs from 1 to max_seq_held are held as rows, as a bitmap,
 *   read table by table so a long run shows progress (M-069).
 *
 * A seq that isn't held is not always a loss: the agent skips numbers after a
 * crash (it reserves ranges, ingest-api.md §3.6), and coverage_gaps keeps one
 * row per gap with only its first and last seq (M-015), so a record merged in
 * between has no row. Executable records are read from executable_sightings,
 * one row per record (M-073), not from executables, whose row may belong to
 * another agent on the host.
 * process_command_lines is never read here (MS-SEC-07): process_events holds
 * the same seqs.
 */
final class AgentLedger
{
    /** Above this, the bitmap (max_seq_held / 8 bytes) is not built. */
    public const MAX_BITMAP_SEQ = 400_000_000;

    /** Tables whose rows keep the seq range of several records. */
    private const MERGED = ['coverage_gaps'];

    /** Tables never read: sensitive (MS-SEC-07), not records, or merged across agents (executables, M-073). */
    private const SKIP = ['process_command_lines', 'ingest_batches', 'agent_heartbeats', 'executables'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array<string, mixed> */
    public function totals(int $agentPk): array
    {
        $a = $this->pdo->prepare(
            'SELECT max_seq_held, last_ingest_at, seq_regression_at, last_heartbeat_at, queue_records, queue_bytes,
                    queue_dropped_records, queue_undeliverable_records, queue_undeliverable_dropped
               FROM agents WHERE id = ?'
        );
        $a->execute([$agentPk]);
        $row = $a->fetch() ?: [];
        $b = $this->pdo->prepare(
            'SELECT COUNT(*) AS requests,
                    COALESCE(SUM(http_status = 200), 0) AS answered,
                    COALESCE(SUM(line_count), 0) AS lines_received,
                    COALESCE(SUM(stored_count), 0) AS stored,
                    COALESCE(SUM(duplicate_count), 0) AS duplicates,
                    COALESCE(SUM(quarantined_count), 0) AS quarantined,
                    MIN(received_at) AS first_request_at
               FROM ingest_batches WHERE agent_pk = ?'
        );
        $b->execute([$agentPk]);
        $h = $this->pdo->prepare(
            'SELECT last_acked_seq FROM agent_heartbeats WHERE agent_pk = ? ORDER BY received_at DESC LIMIT 1'
        );
        $h->execute([$agentPk]);
        $q = $this->pdo->prepare('SELECT COUNT(*) FROM quarantine WHERE agent_pk = ?');
        $q->execute([$agentPk]);
        $acked = $h->fetchColumn();
        $sums = $b->fetch() ?: [];
        return $row + array_map('intval', array_diff_key($sums, ['first_request_at' => 1]))
            + [
                'first_request_at' => $sums['first_request_at'] ?? null,
                'heartbeat_acked_seq' => $acked === false || $acked === null ? null : (int) $acked,
                'quarantine_rows' => (int) $q->fetchColumn(),
            ];
    }

    /**
     * The tables read for seqs: every table in the map with agent_pk and seq,
     * and the two merged ones with first_seq and last_seq.
     *
     * @return array<string, list<string>> table => seq columns
     */
    public static function seqTables(): array
    {
        $out = [];
        foreach (TableMap::tables() as $t) {
            if (in_array($t, self::SKIP, true)) {
                continue;
            }
            $c = TableMap::columns($t);
            if (!isset($c['agent_pk'])) {
                continue;
            }
            if (in_array($t, self::MERGED, true)) {
                $out[$t] = ['first_seq', 'last_seq'];
            } elseif (isset($c['seq'])) {
                $out[$t] = ['seq'];
            }
        }
        ksort($out);
        return $out;
    }

    /**
     * Marks every held seq from 1 to $maxSeq. Quarantined lines count as held
     * (they are kept, MS-ING-05).
     *
     * @param (callable(string, int): void)|null $progress table, seqs read so far
     * @return array{bitmap: string, rows: array<string, int>}
     */
    public function seqs(int $agentPk, int $maxSeq, ?callable $progress = null): array
    {
        if ($maxSeq > self::MAX_BITMAP_SEQ) {
            throw new \RangeException("max_seq_held $maxSeq is too large to check seq by seq");
        }
        $bitmap = str_repeat("\0", intdiv($maxSeq, 8) + 1);
        $rows = [];
        $tables = self::seqTables() + ['quarantine' => ['seq']];
        $buffered = $this->pdo->getAttribute(\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY);
        $this->pdo->setAttribute(\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY, false);
        try {
            foreach ($tables as $t => $cols) {
                $n = 0;
                foreach ($cols as $col) {
                    // Names come from the generated table map, never from input.
                    $s = $this->pdo->prepare("SELECT `$col` FROM `$t` WHERE agent_pk = ? AND `$col` BETWEEN 1 AND ?");
                    $s->execute([$agentPk, $maxSeq]);
                    while (($v = $s->fetchColumn()) !== false) {
                        self::mark($bitmap, (int) $v);
                        if ((++$n % 500_000) === 0 && $progress !== null) {
                            $progress($t, $n);
                        }
                    }
                    $s->closeCursor();
                }
                $rows[$t] = $n;
                if ($progress !== null) {
                    $progress($t, $n);
                }
            }
        } finally {
            $this->pdo->setAttribute(\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY, $buffered);
        }
        return ['bitmap' => $bitmap, 'rows' => $rows];
    }

    public static function mark(string &$bitmap, int $seq): void
    {
        $i = $seq >> 3;
        if ($seq >= 1 && $i < strlen($bitmap)) {
            $bitmap[$i] = chr(ord($bitmap[$i]) | (1 << ($seq & 7)));
        }
    }

    /**
     * The seqs from 1 to $maxSeq that aren't marked: how many, and the first
     * $limit ranges.
     *
     * @return array{held: int, missing: int, ranges: list<array{int, int}>}
     */
    public static function gaps(string $bitmap, int $maxSeq, int $limit = 20): array
    {
        $missing = 0;
        $ranges = [];
        $start = null;
        for ($seq = 1; $seq <= $maxSeq + 1; $seq++) {
            $i = $seq >> 3;
            // Skip whole bytes that are all held.
            if (($seq & 7) === 0 && $start === null && $seq + 7 <= $maxSeq && ($bitmap[$i] ?? "\0") === "\xff") {
                $seq += 7;
                continue;
            }
            $held = $seq <= $maxSeq && (ord($bitmap[$i] ?? "\0") & (1 << ($seq & 7))) !== 0;
            if (!$held && $seq <= $maxSeq) {
                $missing++;
                $start ??= $seq;
            } elseif ($start !== null) {
                if (count($ranges) < $limit) {
                    $ranges[] = [$start, $seq - 1];
                }
                $start = null;
            }
        }
        return ['held' => $maxSeq - $missing, 'missing' => $missing, 'ranges' => $ranges];
    }

    /** @param list<array{int, int}> $ranges */
    public static function rangeText(array $ranges): string
    {
        return implode(', ', array_map(
            static fn (array $r): string => $r[0] === $r[1] ? (string) $r[0] : "{$r[0]}-{$r[1]}",
            $ranges,
        ));
    }
}
