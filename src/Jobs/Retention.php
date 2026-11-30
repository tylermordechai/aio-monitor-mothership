<?php

declare(strict_types=1);

namespace Aio\Jobs;

use Aio\Util\Time;
use PDO;

/**
 * Drops what is past its keep period (MS-DAT-02, MS-SEC-08, MS-SEC-09; M-078).
 *
 * - drop_partition tables lose whole partitions whose every row is too old. A
 *   partition of detail is dropped only when every summary of its days is
 *   built and up to date (Summaries::blockers); those summaries are then
 *   frozen first, so late lines can't replace them with smaller ones.
 * - Command lines have no summary, so nothing can hold them back. When a day of them goes,
 *   process_events.has_command_line is cleared for it, and the host page says
 *   "cleared" instead of offering a line that is gone.
 * - delete_rows tables are deleted in batches with progress (M-069).
 * - Before inventory is dropped, hosts.last_inventory_at keeps the date of
 *   each host's last complete inventory (M-075).
 */
final class Retention
{
    private const BATCH = 5000;

    public function __construct(
        private readonly PDO $pdo,
        private readonly PartitionStore $store,
        private readonly Summaries $summaries,
    ) {
    }

    /**
     * @param callable(string): void $say
     * @param ?list<string> $only
     * @return array{dropped: int, deleted: int, held: array<string, string>, failed: array<string, string>}
     *   held: table => why a partition that is past its period was kept
     */
    public function run(string $today, callable $say, bool $dryRun = false, ?int $testDays = null, ?array $only = null): array
    {
        $out = ['dropped' => 0, 'deleted' => 0, 'held' => [], 'failed' => []];
        $this->store->shortLockWait();
        if (!$dryRun) {
            $this->keepInventoryDates();
        }
        $tables = $this->store->tables();
        foreach ($this->store->policies() as $t => $p) {
            if ($only !== null && !in_array($t, $only, true)) {
                continue;
            }
            $keep = RetentionRules::forRun($t, $p, $testDays);
            try {
                if ($p['method'] === 'drop_partition') {
                    if (!isset($tables[$t])) {
                        throw new \RuntimeException('not a partitioned table');
                    }
                    $this->dropOld($t, $tables[$t]['partitions'], $today, $keep, $say, $dryRun, $out);
                } elseif ($p['method'] === 'delete_rows') {
                    $this->deleteOld($t, PartitionPlan::cutoff($today, $keep), $say, $dryRun, $out);
                }
            } catch (\Throwable $e) {
                $out['failed'][$t] = $e->getMessage();
                $say("  $t: FAILED: " . $e->getMessage());
            }
        }
        return $out;
    }

    /**
     * @param list<array{name: string, bound: ?string}> $partitions
     * @param callable(string): void $say
     * @param array{dropped: int, deleted: int, held: array<string, string>, failed: array<string, string>} $out
     */
    private function dropOld(string $t, array $partitions, string $today, int $keep, callable $say, bool $dryRun, array &$out): void
    {
        $names = [];
        $t0 = microtime(true);
        foreach (PartitionPlan::expired($partitions, $today, $keep) as $x) {
            $why = $this->summaries->blockers($t, $x['lower'], $x['bound']);
            if ($why !== []) {
                // Older days first: nothing after a held day is dropped either.
                $out['held'][$t] = count($why) . ' summaries not up to date, first ' . $why[0];
                $say("  $t: kept {$x['name']} and later: " . $out['held'][$t]);
                break;
            }
            if (!$dryRun) {
                $this->summaries->freeze($t, $x['bound']);
                $this->store->drop($t, $x['name']);
                $this->keptFrom($t, $x['bound']);
                if ($t === 'process_command_lines') {
                    $this->clearFlags($x['lower'], $x['bound']);
                }
            }
            $names[] = $x['name'];
            $out['dropped']++;
        }
        if ($names !== []) {
            $say(sprintf(
                '  %-30s %s %d partitions older than %d days: %s%s%s',
                $t,
                $dryRun ? 'would drop' : 'dropped',
                count($names),
                $keep,
                $names[0],
                count($names) > 1 ? ' to ' . $names[count($names) - 1] : '',
                $dryRun ? '' : sprintf(' (%.1f s)', microtime(true) - $t0),
            ));
        }
    }

    /** MS-SEC-09: the flag goes with the command line, in batches over that day only. */
    private function clearFlags(?string $lower, string $bound): void
    {
        $sql = 'UPDATE process_events SET has_command_line = FALSE WHERE ts < ?'
            . ($lower === null ? '' : ' AND ts >= ?') . ' AND has_command_line LIMIT ' . self::BATCH;
        $s = $this->pdo->prepare($sql);
        do {
            $s->execute($lower === null ? [$bound] : [$bound, $lower]);
        } while ($s->rowCount() >= self::BATCH);
    }

    /**
     * @param callable(string): void $say
     * @param array{dropped: int, deleted: int, held: array<string, string>, failed: array<string, string>} $out
     */
    private function deleteOld(string $t, string $cutoff, callable $say, bool $dryRun, array &$out): void
    {
        $col = RetentionRules::AGE_COLUMN[$t] ?? null;
        if ($col === null) {
            throw new \RuntimeException('no age column is known for this table');
        }
        // Table and column come from RetentionRules, never from input.
        if ($dryRun) {
            $c = $this->pdo->prepare("SELECT COUNT(*) FROM `$t` WHERE `$col` < ?");
            $c->execute([$cutoff]);
            $n = (int) $c->fetchColumn();
            if ($n > 0) {
                $say(sprintf('  %-30s would delete %s rows before %s', $t, number_format($n), $cutoff));
            }
            $out['deleted'] += $n;
            return;
        }
        $s = $this->pdo->prepare("DELETE FROM `$t` WHERE `$col` < ? LIMIT " . self::BATCH);
        $n = 0;
        $t0 = $said = microtime(true);
        do {
            $s->execute([$cutoff]);
            $n += $s->rowCount();
            if (microtime(true) - $said >= 5) {
                $said = microtime(true);
                $say(sprintf('  %-30s %s rows so far (%.0f s)', $t, number_format($n), $said - $t0));
            }
        } while ($s->rowCount() >= self::BATCH);
        $out['deleted'] += $n;
        if ($n > 0) {
            $say(sprintf('  %-30s deleted %s rows before %s (%.1f s)', $t, number_format($n), $cutoff, microtime(true) - $t0));
        }
    }

    /** The dashboard reads it for "no inventory received in the last N days" (M-075). */
    private function keptFrom(string $t, string $day): void
    {
        $this->pdo->prepare(
            'INSERT INTO job_state (name, value, updated_at) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE value = GREATEST(value, VALUES(value)), updated_at = VALUES(updated_at)'
        )->execute(['retention.kept_from.' . $t, $day, Time::nowDb()]);
    }

    /** M-075: each host's last complete inventory, kept when its rows go. */
    private function keepInventoryDates(): void
    {
        $u = $this->pdo->prepare('UPDATE hosts SET last_inventory_at = ? WHERE id = ? AND (last_inventory_at IS NULL OR last_inventory_at < ?)');
        foreach ($this->pdo->query("SELECT host_pk, MAX(ts) AS m FROM inventory_snapshots WHERE event = 'end' GROUP BY host_pk")->fetchAll() as $r) {
            $u->execute([$r['m'], (int) $r['host_pk'], $r['m']]);
        }
    }

    /**
     * bin/retention.php set: the change and its audit row in one transaction
     * (MS-SEC-08). Throws \InvalidArgumentException when it isn't allowed.
     */
    public function setPolicy(string $table, int $days, string $actor): int
    {
        $this->pdo->beginTransaction();
        try {
            $policies = $this->store->policies();
            $why = RetentionRules::refusal($table, $days, $policies);
            if ($why !== null) {
                throw new \InvalidArgumentException($why);
            }
            $old = $policies[$table]['keep_days'];
            $this->pdo->prepare('UPDATE retention_policies SET keep_days = ? WHERE table_name = ?')->execute([$days, $table]);
            $this->pdo->prepare('INSERT INTO audit_log (at, username, action, target_type, target_id, details) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([Time::nowDb(), mb_substr($actor, 0, 100), 'change_retention', 'retention_policy', $table, json_encode(['from_days' => $old, 'to_days' => $days])]);
            $this->pdo->commit();
            return $old;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }
}
