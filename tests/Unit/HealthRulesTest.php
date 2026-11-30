<?php

declare(strict_types=1);

namespace Aio\Tests\Unit;

use Aio\Config;
use Aio\Health\HealthChecks;
use Aio\Health\HealthRules;
use Aio\Web\View;
use PHPUnit\Framework\TestCase;

/** MS-OPS-05: every health check fires and clears (M-079). */
final class HealthRulesTest extends TestCase
{
    /** @param array{state: string, message: string} $r */
    private static function is(string $state, array $r, string $why = ''): void
    {
        self::assertSame($state, $r['state'], $why . ' ' . $r['message']);
        self::assertNotSame('', $r['message']);
    }

    public function testDisk(): void
    {
        self::is('ok', HealthRules::disk(50.0, 20, 10));
        self::is('ok', HealthRules::disk(20.0, 20, 10));
        self::is('warn', HealthRules::disk(19.9, 20, 10));
        self::is('fail', HealthRules::disk(9.9, 20, 10));
        self::is('fail', HealthRules::disk(null, 20, 10));
    }

    public function testDatabaseNeverShowsTheErrorText_MS_SEC_10(): void
    {
        self::is('ok', HealthRules::database(null));
        $r = HealthRules::database("Access denied for user 'aio_maint'@'localhost' (using password: YES)");
        self::is('fail', $r);
        self::assertStringNotContainsString('aio_maint', $r['message']);
    }

    public function testIngestRateFailsOnlyWhenAgentsCheckInButNothingIsStored(): void
    {
        self::is('fail', HealthRules::ingestRate(3, 0, 900));
        self::is('ok', HealthRules::ingestRate(3, 5, 900));
        self::is('ok', HealthRules::ingestRate(0, 0, 900), 'no agent is online: nothing is expected');
    }

    public function testIngestErrors(): void
    {
        self::is('warn', HealthRules::ingestErrors(100, 6, 5, 20));
        self::is('ok', HealthRules::ingestErrors(100, 5, 5, 20));
        self::is('ok', HealthRules::ingestErrors(3, 3, 5, 20), 'too few to say');
        self::is('ok', HealthRules::ingestErrors(0, 0, 5, 20));
    }

    public function testQuarantine(): void
    {
        self::is('warn', HealthRules::quarantine(1, 86_400));
        self::is('ok', HealthRules::quarantine(0, 86_400));
    }

    public function testJobs(): void
    {
        self::is('ok', HealthRules::job('It', 'ok', 3600, 93_600));
        self::is('fail', HealthRules::job('It', 'ok', 93_601, 93_600), 'too long ago');
        self::is('fail', HealthRules::job('It', 'failed', 3600, 93_600), 'the last run failed');
        self::is('fail', HealthRules::job('It', null, null, 600), 'never');
    }

    public function testPartitionsAhead(): void
    {
        $a = static fn (int $d, int $m): array => ['net_flows' => ['unit' => 'day', 'ahead' => $d], 'snapshots' => ['unit' => 'day', 'ahead' => 7], 'daily_host_traffic' => ['unit' => 'month', 'ahead' => $m]];
        self::is('ok', HealthRules::partitionsAhead($a(7, 2), 7, 2, 2));
        self::is('warn', HealthRules::partitionsAhead($a(6, 2), 7, 2, 2));
        self::assertStringContainsString('net_flows', HealthRules::partitionsAhead($a(6, 2), 7, 2, 2)['message']);
        self::is('warn', HealthRules::partitionsAhead($a(7, 1), 7, 2, 2));
        self::is('fail', HealthRules::partitionsAhead($a(1, 2), 7, 2, 2));
        self::is('fail', HealthRules::partitionsAhead([], 7, 2, 2));
    }

    public function testCertificates(): void
    {
        $now = 1_800_000_000;
        self::is('ok', HealthRules::certificates(['a' => $now + 31 * 86_400], $now, 30));
        self::is('warn', HealthRules::certificates(['a' => $now + 29 * 86_400], $now, 30));
        self::is('fail', HealthRules::certificates(['a' => $now - 1, 'b' => $now + 86_400], $now, 30));
        self::is('fail', HealthRules::certificates(['a' => null], $now, 30), "can't be read");
    }

    public function testCrlAndReboot(): void
    {
        self::is('ok', HealthRules::crl('ok', 'm'));
        self::is('warn', HealthRules::crl('warn', 'm'));
        self::is('fail', HealthRules::crl('expired', 'm'));
        self::is('fail', HealthRules::crl('never', 'm'));
        self::is('ok', HealthRules::reboot(false));
        self::is('warn', HealthRules::reboot(true));
    }

    public function testWithoutADatabaseTheOtherChecksStillRun(): void
    {
        $r = (new HealthChecks(Config::fromArray(['ingest' => ['disk_path' => __DIR__], 'health' => ['cert_files' => []]])))->run(null, 'down', time());
        self::assertSame('fail', $r['database']['state']);
        self::assertSame('na', $r['enrichment']['state']);
        self::assertArrayHasKey('disk', $r);
        self::assertArrayNotHasKey('quarantine', $r);
    }

    public function testMsSec05TheHealthAndRetentionPagesEscape(): void
    {
        $evil = '<script>alert(1)</script>';
        $view = new View(dirname(__DIR__, 2) . '/templates');
        $user = ['id' => 1, 'username' => 'a', 'display_name' => null, 'role' => 'admin'];
        $html = $view->render('health', ['user' => $user, 'csrf' => 'x', 'health' => [
            'stale' => false, 'last' => '2026-12-01 10:00:00.000000', 'problems' => 1, 'worst' => 'fail',
            'rows' => [['name' => 'disk', 'title' => 'Disk', 'state' => 'fail', 'message' => $evil, 'since' => '2026-12-01 09:00:00.000000', 'checked_at' => '2026-12-01 10:00:00.000000']],
        ]]);
        $html .= $view->render('admin-retention', ['user' => $user, 'csrf' => 'x',
            'policies' => ['net_flows' => ['keep_days' => 90, 'method' => 'drop_partition', 'unit' => 'day', 'note' => $evil]],
            'keptFrom' => ['net_flows' => $evil],
            'runs' => [['job' => $evil, 'started_at' => '2026-12-01 01:15:00', 'finished_at' => null, 'status' => 'running']],
        ]);
        self::assertStringNotContainsString('<script>', $html);
        self::assertSame(4, substr_count($html, '&lt;script&gt;'));
        self::assertStringContainsString('Problem', $html);
        self::assertStringContainsString('2026-12-01 09:00:00', $html);
    }
}
