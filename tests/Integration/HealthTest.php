<?php

declare(strict_types=1);

namespace Aio\Tests\Integration;

use Aio\Config;
use Aio\Health\HealthChecks;
use Aio\Health\HealthStore;
use Aio\Health\HealthView;
use Aio\Util\Time;
use PDO;
use PHPUnit\Framework\TestCase;

/** MS-OPS-05, MS-OPS-06 against a real MariaDB: results, alerts and the page's data (M-079). */
final class HealthTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = TestDb::pdo($this);
    }

    /** @return array<string, mixed> */
    private function alerts(string $check): array
    {
        $s = $this->pdo->prepare("SELECT a.state, a.severity FROM alerts a JOIN alert_rules r ON r.id = a.rule_id WHERE r.code = 'MS-OPS-06' AND a.finding_key = ? ORDER BY a.id");
        $s->execute(['health:' . $check]);
        return $s->fetchAll();
    }

    public function testAProblemOpensOneAlertAndClearingClosesIt_MS_OPS_06(): void
    {
        $store = new HealthStore($this->pdo);
        $r = static fn (string $s): array => ['disk' => ['state' => $s, 'message' => "disk is $s"]];
        self::assertSame(['opened' => [], 'closed' => []], $store->save($r('ok'), Time::nowDb()));
        self::assertSame(['disk'], $store->save($r('warn'), '2026-12-01 10:00:00.000000')['opened']);
        self::assertSame([], $store->save($r('fail'), '2026-12-01 10:01:00.000000')['opened'], 'still the same problem');
        self::assertSame([['state' => 'open', 'severity' => 'high']], $this->alerts('disk'));
        self::assertSame(['disk'], $store->save($r('ok'), '2026-12-01 10:02:00.000000')['closed']);
        self::assertSame(['disk'], $store->save($r('warn'), '2026-12-01 10:03:00.000000')['opened'], 'a new problem is a new alert');
        self::assertSame(['closed', 'open'], array_column($this->alerts('disk'), 'state'));
        $s = $this->pdo->query("SELECT state, since FROM health_checks WHERE name = 'disk'")->fetch();
        self::assertSame('warn', $s['state']);
        self::assertStringStartsWith('2026-12-01 10:03:00', $s['since']);
        $store->save($r('warn'), '2026-12-01 10:04:00.000000');
        self::assertStringStartsWith('2026-12-01 10:03:00', (string) $this->pdo->query("SELECT since FROM health_checks WHERE name = 'disk'")->fetchColumn(), 'since is when it started');
        $store->save($r('ok'), '2026-12-01 10:05:00.000000');
    }

    public function testEveryDatabaseCheckCanBeMeasured_MS_OPS_05(): void
    {
        $results = (new HealthChecks(Config::fromArray([])))->run($this->pdo, null, time());
        self::assertSame(array_keys(HealthChecks::TITLES), array_keys($results));
        foreach ($results as $name => $r) {
            self::assertStringNotContainsString('could not be made', $r['message'], $name);
        }
        (new HealthStore($this->pdo))->save($results, Time::nowDb());
        $v = new HealthView($this->pdo, 300);
        self::assertFalse($v->load(time())['stale']);
        self::assertCount(count(HealthChecks::TITLES), $v->load(time())['rows']);
        $old = $v->load(time() + 3600);
        self::assertTrue($old['stale']);
        self::assertSame('fail', $old['worst'], 'checks that stopped running are a problem themselves');
    }

    public function testQuarantineAndIngestChecksReadTheTables_MS_OPS_05(): void
    {
        $a = TestDb::agent($this->pdo, 'SIM-HEALTH');
        $c = Config::fromArray(['health' => ['quarantine_window_s' => 3600, 'ingest_error_window_s' => 3600, 'ingest_error_warn_percent' => 0, 'ingest_error_min_requests' => 1]]);
        $now = Time::nowDb();
        $this->pdo->prepare('INSERT INTO ingest_batches (received_at, agent_pk, http_status, bytes_compressed, duration_ms) VALUES (?, ?, 400, 1, 1)')->execute([$now, $a['agent_pk']]);
        $this->pdo->prepare("INSERT INTO quarantine (received_day, received_at, agent_pk, batch_pk, reason, line_sha256, line_bytes, line) VALUES (?, ?, ?, 1, 'test', ?, 1, 'x')")
            ->execute([substr($now, 0, 10), $now, $a['agent_pk'], random_bytes(32)]);
        $r = (new HealthChecks($c))->run($this->pdo, null, time());
        self::assertSame('warn', $r['quarantine']['state']);
        self::assertSame('warn', $r['ingest_errors']['state']);
    }
}
