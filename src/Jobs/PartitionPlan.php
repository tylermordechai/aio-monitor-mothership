<?php

declare(strict_types=1);

namespace Aio\Jobs;

/**
 * Which partitions a table needs and which have expired (MS-DAT-02, M-010,
 * M-076). Pure: no database, so every rule is unit tested.
 *
 * A table has p_start, then one partition per day (pYYYYMMDD) or month
 * (pYYYYMM), then p_future. Bounds are "less than" and UTC midnight. New
 * partitions are split off p_future, which stays last and, in normal running,
 * empty.
 */
final class PartitionPlan
{
    public const FUTURE = 'p_future';

    /**
     * The first run on a fresh or long-stopped server: what is older than this
     * shares one partition, so it doesn't make hundreds of empty ones.
     */
    private const BACK = ['day' => 95, 'month' => 26];

    private const MAX_AHEAD = 400;

    /**
     * Reads information_schema.PARTITIONS.PARTITION_DESCRIPTION: a quoted date
     * or MAXVALUE (null).
     */
    public static function bound(string $description): ?string
    {
        $d = trim($description);
        if (strtoupper($d) === 'MAXVALUE') {
            return null;
        }
        if (preg_match("/^'?(\d{4}-\d{2}-\d{2})( 00:00:00)?'?$/", $d, $m) !== 1) {
            throw new \RuntimeException("a partition bound that isn't a UTC day: $description");
        }
        return $m[1];
    }

    /**
     * The partitions to split off p_future so that $ahead more days (or
     * months) than today's are covered.
     *
     * @param list<array{name: string, bound: ?string}> $existing in order; bound null is MAXVALUE
     * @return list<array{name: string, bound: string}>
     */
    public static function toCreate(array $existing, string $unit, string $today, int $ahead): array
    {
        if (!in_array(null, array_column($existing, 'bound'), true)) {
            throw new \RuntimeException('no p_future partition to split');
        }
        $highest = self::highest($existing);
        $start = self::floor($unit, $today);
        // The last bound: the end of today plus $ahead units.
        $end = self::add($unit, $start, $ahead + 1);
        $lower = $highest ?? $start;
        if ($unit === 'month' && substr($lower, 8) !== '01') {
            throw new \RuntimeException("a table partitioned by month with the bound $lower");
        }
        $out = [];
        $oldest = self::add($unit, $start, -self::BACK[$unit]);
        if (strcmp($lower, $oldest) < 0) {
            $out[] = ['name' => self::name($unit, self::add($unit, $oldest, -1)), 'bound' => $oldest];
            $lower = $oldest;
        }
        while (strcmp($lower, $end) < 0) {
            $next = self::add($unit, $lower, 1);
            $out[] = ['name' => self::name($unit, $lower), 'bound' => $next];
            $lower = $next;
        }
        return $out;
    }

    /**
     * How many whole units after today's have their own partition.
     *
     * @param list<array{name: string, bound: ?string}> $existing
     */
    public static function ahead(array $existing, string $unit, string $today): int
    {
        $highest = self::highest($existing);
        $n = -1;
        if ($highest !== null) {
            $b = self::floor($unit, $today);
            while (strcmp($b, $highest) < 0 && $n < self::MAX_AHEAD) {
                $b = self::add($unit, $b, 1);
                $n++;
            }
        }
        return max(0, $n);
    }

    /**
     * The partitions whose every row is older than $keepDays whole days before
     * today (UTC). p_future never expires.
     *
     * @param list<array{name: string, bound: ?string}> $existing in order
     * @return list<array{name: string, lower: ?string, bound: string}> lower null: nothing before it
     */
    public static function expired(array $existing, string $today, int $keepDays): array
    {
        if ($keepDays < 1) {
            throw new \InvalidArgumentException('keep_days must be at least 1');
        }
        $cutoff = self::cutoff($today, $keepDays);
        $out = [];
        $lower = null;
        foreach ($existing as $p) {
            if ($p['bound'] === null) {
                break;
            }
            if (strcmp($p['bound'], $cutoff) <= 0) {
                $out[] = ['name' => $p['name'], 'lower' => $lower, 'bound' => $p['bound']];
            }
            $lower = $p['bound'];
        }
        return $out;
    }

    /** The first day still kept. */
    public static function cutoff(string $today, int $keepDays): string
    {
        return self::add('day', $today, -$keepDays);
    }

    public static function add(string $unit, string $day, int $n): string
    {
        $d = new \DateTimeImmutable($day . ' 00:00:00', new \DateTimeZone('UTC'));
        return $d->modify(sprintf('%+d %s', $n, $unit === 'month' ? 'month' : 'day'))->format('Y-m-d');
    }

    /** @param list<array{name: string, bound: ?string}> $existing */
    private static function highest(array $existing): ?string
    {
        $bounds = array_filter(array_column($existing, 'bound'), static fn ($b): bool => $b !== null);
        return $bounds === [] ? null : max($bounds);
    }

    private static function floor(string $unit, string $day): string
    {
        return $unit === 'month' ? substr($day, 0, 8) . '01' : $day;
    }

    private static function name(string $unit, string $lower): string
    {
        $n = str_replace('-', '', $lower);
        return 'p' . ($unit === 'month' ? substr($n, 0, 6) : $n);
    }
}
