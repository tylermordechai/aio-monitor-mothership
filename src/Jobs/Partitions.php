<?php

declare(strict_types=1);

namespace Aio\Jobs;

/**
 * Partitions 7 days ahead for every partitioned table (MS-DAT-02, M-076): a
 * partition per day, or per month (this one and 2 more) for the daily_host_*
 * summaries. Running it again does nothing. A table that fails doesn't stop
 * the others.
 */
final class Partitions
{
    public const DAYS_AHEAD = 7;       // MS-DAT-02
    public const MONTHS_AHEAD = 2;

    public function __construct(private readonly PartitionStore $store)
    {
    }

    /**
     * @param callable(string): void $say
     * @param ?list<string> $only
     * @return array{tables: int, made: int, failed: array<string, string>}
     */
    public function run(string $today, callable $say, ?array $only = null, bool $dryRun = false): array
    {
        $this->store->shortLockWait();
        $tables = $this->store->tables();
        $policies = $this->store->policies();
        $made = 0;
        $n = 0;
        $failed = [];
        foreach ($policies as $t => $p) {
            if ($p['method'] !== 'drop_partition' || ($only !== null && !in_array($t, $only, true))) {
                continue;
            }
            $n++;
            try {
                if (!isset($tables[$t])) {
                    throw new \RuntimeException('not a partitioned table');
                }
                $new = PartitionPlan::toCreate($tables[$t]['partitions'], $p['unit'], $today, self::wanted($p['unit']));
                if ($new === []) {
                    continue;
                }
                $t0 = microtime(true);
                if (!$dryRun) {
                    $this->store->split($t, $tables[$t]['type'], $new);
                }
                $made += count($new);
                $say(sprintf(
                    '  %-30s %s %d, %s to %s%s',
                    $t,
                    $dryRun ? 'would make' : 'made',
                    count($new),
                    $new[0]['name'],
                    $new[count($new) - 1]['name'],
                    $dryRun ? '' : sprintf(' (%.1f s)', microtime(true) - $t0),
                ));
            } catch (\Throwable $e) {
                $failed[$t] = $e->getMessage();
                $say("  $t: FAILED: " . $e->getMessage());
            }
        }
        // A partitioned table without a policy would grow in p_future for ever.
        if ($only === null) {
            foreach (array_keys($tables) as $t) {
                if (($policies[$t]['method'] ?? null) !== 'drop_partition') {
                    $failed[$t] = 'partitioned, but retention_policies has no drop_partition row for it';
                    $say("  $t: FAILED: " . $failed[$t]);
                }
            }
        }
        return ['tables' => $n, 'made' => $made, 'failed' => $failed];
    }

    public static function wanted(string $unit): int
    {
        return $unit === 'month' ? self::MONTHS_AHEAD : self::DAYS_AHEAD;
    }

    /** @return array<string, array{unit: string, ahead: int}> per table, for the health check and setup/12 */
    public function ahead(string $today): array
    {
        $out = [];
        $tables = $this->store->tables();
        foreach ($this->store->policies() as $t => $p) {
            if ($p['method'] === 'drop_partition') {
                $out[$t] = [
                    'unit' => $p['unit'],
                    'ahead' => isset($tables[$t]) ? PartitionPlan::ahead($tables[$t]['partitions'], $p['unit'], $today) : 0,
                ];
            }
        }
        return $out;
    }
}
