<?php

declare(strict_types=1);

namespace Aio\Tests\Unit;

use Aio\Jobs\RetentionRules;
use Aio\Jobs\Summaries;
use Aio\Jobs\SummarySql;
use PHPUnit\Framework\TestCase;

/** MS-DAT-02, MS-SEC-08, MS-SEC-09: the keep periods (M-078), and the pure parts of the summaries (M-077). */
final class RetentionRulesTest extends TestCase
{
    /** @return array{keep_days: int, method: string, unit: string} */
    private static function policy(int $days, string $method = 'drop_partition', string $unit = 'day'): array
    {
        return ['keep_days' => $days, 'method' => $method, 'unit' => $unit];
    }

    public function testAuditLogAndCommandLineLimitsHoldWhateverTheTableSays_MS_SEC_08_MS_SEC_09(): void
    {
        self::assertSame(730, RetentionRules::effective('audit_log', 5));
        self::assertSame(900, RetentionRules::effective('audit_log', 900));
        self::assertSame(30, RetentionRules::effective('process_command_lines', 365));
        self::assertSame(1, RetentionRules::effective('net_flows', 0));
    }

    public function testATestRunShortensOnlyAgentDetail_M_075(): void
    {
        self::assertSame(5, RetentionRules::forRun('net_flows', self::policy(90), 5));
        self::assertSame(5, RetentionRules::forRun('process_command_lines', self::policy(30), 5));
        self::assertSame(90, RetentionRules::forRun('net_flows', self::policy(90), null));
        self::assertSame(90, RetentionRules::forRun('net_flows', self::policy(90), 400), 'never longer than the policy');
        foreach ([
            ['audit_log', self::policy(730, 'delete_rows')],
            ['inventory_changes', self::policy(730)],
            ['daily_host_traffic', self::policy(730, 'drop_partition', 'month')],
        ] as [$t, $p]) {
            self::assertSame(730, RetentionRules::forRun($t, $p, 5), $t);
        }
        self::assertSame(30, RetentionRules::forRun('ingest_batches', self::policy(30), 5));
        self::assertSame(90, RetentionRules::forRun('quarantine', self::policy(90), 5));
        self::assertSame(90, RetentionRules::forRun('executables', self::policy(90, 'delete_rows'), 5));
    }

    public function testRefusedChanges_MS_SEC_08_MS_SEC_09(): void
    {
        $p = [
            'audit_log' => self::policy(730, 'delete_rows'),
            'process_command_lines' => self::policy(30),
            'net_flows' => self::policy(90),
            'flow_conn_hourly' => self::policy(90),
            'daily_host_traffic' => self::policy(730, 'drop_partition', 'month'),
            'daily_host_destinations' => self::policy(730, 'drop_partition', 'month'),
            'summary_days' => self::policy(730, 'delete_rows'),
        ];
        self::assertStringContainsString('MS-SEC-08', (string) RetentionRules::refusal('audit_log', 729, $p));
        self::assertNull(RetentionRules::refusal('audit_log', 730, $p));
        self::assertStringContainsString('MS-SEC-09', (string) RetentionRules::refusal('process_command_lines', 31, $p));
        self::assertNull(RetentionRules::refusal('process_command_lines', 14, $p));
        self::assertNotNull(RetentionRules::refusal('daily_host_traffic', 89, $p), 'a summary shorter than its detail');
        self::assertNotNull(RetentionRules::refusal('net_flows', 731, $p), 'detail longer than its summary');
        self::assertNotNull(RetentionRules::refusal('summary_days', 700, $p));
        self::assertNotNull(RetentionRules::refusal('daily_host_traffic', 800, $p), 'summary_days first');
        self::assertNull(RetentionRules::refusal('net_flows', 60, $p));
        self::assertNotNull(RetentionRules::refusal('net_flows', 0, $p));
        self::assertNotNull(RetentionRules::refusal('users', 90, $p));
    }

    public function testOverlappingGapsCountOnce(): void
    {
        $f = 1000.0;
        $t = 2000.0;
        self::assertSame(0, Summaries::gapSeconds([], $f, $t));
        self::assertSame(300, Summaries::gapSeconds([[1100.0, 1300.0], [1200.0, 1400.0]], $f, $t));
        self::assertSame(300, Summaries::gapSeconds([[1200.0, 1250.0], [1100.0, 1400.0]], $f, $t), 'one inside the other');
        self::assertSame(1000, Summaries::gapSeconds([[500.0, null]], $f, $t), 'open all day');
        self::assertSame(250, Summaries::gapSeconds([[500.0, 1050.0], [1800.0, 5000.0]], $f, $t), 'cut at the day');
    }

    public function testEverySummaryHasItsQueries(): void
    {
        foreach (array_keys(Summaries::SOURCES) as $s) {
            foreach ([SummarySql::fromStored($s), SummarySql::fromDetail($s)] as $sql) {
                self::assertSame(2 * SummarySql::spans($s), substr_count($sql, '?'), $s);
            }
            // The gate compares the flow summaries with the agents' records, not with the roll-up.
            self::assertStringNotContainsString('flow_conn_hourly', SummarySql::fromDetail($s));
        }
    }
}
