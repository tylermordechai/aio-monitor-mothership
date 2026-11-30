<?php

declare(strict_types=1);

namespace Aio\Jobs;

/**
 * What a keep period may be (M-078). Checked when a policy is changed
 * (bin/retention.php) and again on every run, so a row edited by hand in the
 * database can't shorten the audit log or lengthen command lines.
 */
final class RetentionRules
{
    /** Never shorter than this. MS-SEC-08: the audit log is kept 2 years. */
    public const MIN = ['audit_log' => 730];

    /** Never longer than this. MS-SEC-09: command lines are cleared after 30 days (confirm). */
    public const MAX = ['process_command_lines' => 30];

    /** delete_rows tables and the column that gives a row's age. */
    public const AGE_COLUMN = [
        'audit_log' => 'at',
        'coverage_gaps' => 'last_ts',
        'agent_lifecycle' => 'ts',
        'executables' => 'last_seen',
        'inventory_link_index' => 'ts',
        'enrollment_failures' => 'at',
        'job_runs' => 'started_at',
        'summary_days' => 'day',
    ];

    /** Not agent detail: never shortened by a test run. */
    private const NOT_DETAIL = ['ingest_batches', 'agent_heartbeats', 'quarantine'];

    /** The keep period a run uses. */
    public static function effective(string $table, int $keepDays): int
    {
        $d = max($keepDays, self::MIN[$table] ?? 1);
        return isset(self::MAX[$table]) ? min($d, self::MAX[$table]) : $d;
    }

    /**
     * The keep period in a test run with a shorter one (the gate, M-075): only
     * agent detail that is dropped by the day and kept at most 90 days, never
     * audit rows, summaries, inventory changes or operations tables; and never
     * longer than the policy.
     *
     * @param array{keep_days: int, method: string, unit: string} $policy
     */
    public static function forRun(string $table, array $policy, ?int $testDays): int
    {
        $keep = self::effective($table, $policy['keep_days']);
        if ($testDays === null || $policy['method'] !== 'drop_partition' || $policy['unit'] !== 'day'
            || $policy['keep_days'] > 90 || in_array($table, self::NOT_DETAIL, true)) {
            return $keep;
        }
        return min($keep, self::effective($table, $testDays));
    }

    /**
     * Why a policy can't be set to $days, or null when it can.
     *
     * @param array<string, array{keep_days: int, method: string, unit: string}> $policies
     */
    public static function refusal(string $table, int $days, array $policies): ?string
    {
        if (!isset($policies[$table])) {
            return "there is no retention policy for $table";
        }
        if ($days < 1 || $days > 3650) {
            return 'days must be between 1 and 3650';
        }
        if ($days < (self::MIN[$table] ?? 1)) {
            return "$table must be kept at least " . self::MIN[$table] . ' days (MS-SEC-08)';
        }
        if (isset(self::MAX[$table]) && $days > self::MAX[$table]) {
            return "$table may be kept at most " . self::MAX[$table] . ' days (MS-SEC-09)';
        }
        // A summary has to outlive the detail it was made from.
        foreach (Summaries::SOURCES as $summary => $sources) {
            foreach ($sources as $src) {
                if ($table === $summary && isset($policies[$src]) && $days < $policies[$src]['keep_days']) {
                    return "$table must be kept at least as long as $src ({$policies[$src]['keep_days']} days)";
                }
                if ($table === $src && isset($policies[$summary]) && $days > $policies[$summary]['keep_days']) {
                    return "$table can't be kept longer than its summary $summary ({$policies[$summary]['keep_days']} days)";
                }
            }
            if ($table === 'summary_days' && isset($policies[$summary]) && $days < $policies[$summary]['keep_days']) {
                return "summary_days must be kept at least as long as $summary ({$policies[$summary]['keep_days']} days)";
            }
            // A summary_days row that is gone would let a frozen day be rebuilt.
            if ($table === $summary && isset($policies['summary_days']) && $days > $policies['summary_days']['keep_days']) {
                return "$table can't be kept longer than summary_days ({$policies['summary_days']['keep_days']} days); raise that first";
            }
        }
        return null;
    }
}
