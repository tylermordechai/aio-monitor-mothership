<?php

declare(strict_types=1);

namespace Aio\Tests\Integration;

use Aio\Auth\ClientCertAuth;
use Aio\Config;
use Aio\Dashboard\HostQuery;
use Aio\Http\Request;
use Aio\Ingest\IngestService;
use Aio\Jobs\FlowRollup;
use Aio\Jobs\JobRun;
use Aio\Jobs\PartitionPlan;
use Aio\Jobs\Partitions;
use Aio\Jobs\PartitionStore;
use Aio\Jobs\Retention;
use Aio\Jobs\Summaries;
use Aio\Jobs\SummaryCheck;
use Aio\Sim\RecordFactory;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Milestone 4 against a real MariaDB (aio_test): partitions, summaries and
 * retention (MS-DAT-02, MS-DAT-03, MS-SEC-08, MS-SEC-09; M-076 to M-078).
 * The tests share the database, so a check is limited to its own host, and
 * nothing here drops p_future, where today's rows of the other tests are.
 */
final class RetentionTest extends TestCase
{
    private PDO $pdo;

    /** @var array{agent_pk: int, agent_id: string, host_pk: int, host_guid: string, hostname: string, cert: string} */
    private array $a;

    private RecordFactory $f;

    private static function quiet(): \Closure
    {
        return static function (string $line): void {
        };
    }

    protected function setUp(): void
    {
        $this->pdo = TestDb::pdo($this);
        $this->a = TestDb::agent($this->pdo, 'SIM-RET');
        $this->f = new RecordFactory($this->a['agent_id'], $this->a['host_guid'], $this->a['hostname']);
    }

    public function testPartitionsAreMadeAheadAndARerunDoesNothing_MS_DAT_02(): void
    {
        $today = gmdate('Y-m-d');
        $only = ['agent_status', 'quarantine', 'daily_host_traffic'];   // a datetime, a date and a month table
        $ts = gmdate('Y-m-d', time() - 86_400) . ' 12:00:00';
        $this->ingest([$this->f->etwStatus((float) strtotime($ts . ' UTC'))]);

        $job = new Partitions(new PartitionStore($this->pdo));
        $r = $job->run($today, self::quiet(), $only);
        self::assertSame([], $r['failed']);
        self::assertSame(3, $r['tables']);
        $ahead = $job->ahead($today);
        self::assertSame(7, $ahead['agent_status']['ahead']);
        self::assertSame(7, $ahead['quarantine']['ahead']);
        self::assertSame(2, $ahead['daily_host_traffic']['ahead']);
        // The row that was in p_future is in its day now, and only there.
        $p = 'p' . str_replace('-', '', substr($ts, 0, 10));
        $s = $this->pdo->prepare("SELECT COUNT(*) FROM agent_status PARTITION (`$p`) WHERE agent_pk = ?");
        $s->execute([$this->a['agent_pk']]);
        self::assertSame(1, (int) $s->fetchColumn());
        self::assertSame(1, TestDb::count($this->pdo, 'agent_status', $this->a['agent_pk']));

        self::assertSame(0, $job->run($today, self::quiet(), $only)['made'], 'a rerun does nothing');
        self::assertSame(2, $job->run(PartitionPlan::add('day', $today, 1), self::quiet(), ['agent_status', 'quarantine'])['made'], 'one day each the next night');
    }

    public function testEveryPartitionedTableHasAPolicy_MS_DAT_02(): void
    {
        $store = new PartitionStore($this->pdo);
        $drop = array_filter($store->policies(), static fn (array $p): bool => $p['method'] === 'drop_partition');
        self::assertEqualsCanonicalizing(array_keys($store->tables()), array_keys($drop));
    }

    public function testSummariesMatchTheDetailAndAreRebuiltForLateRecords_MS_DAT_03(): void
    {
        $day = gmdate('Y-m-d', time() - 2 * 86_400);
        $noon = (float) strtotime($day . ' 12:00:00 UTC');
        $this->ingest(array_merge(
            $this->f->flows($noon, 12),
            $this->f->flows($noon + 3600, 12),
            $this->f->snapshot($noon),
            $this->f->processes($noon, 5),
            [
                $this->f->executable($noon),
                $this->f->inventoryChange($noon),
                $this->f->coverageGap($noon + 1800, $noon, $noon + 600),
                $this->f->coverageGap($noon + 1801, $noon + 300, $noon + 900, 'events_lost'),
            ],
        ));
        $this->rollup();
        $sum = new Summaries($this->pdo, -60);
        foreach (array_keys(Summaries::SOURCES) as $s) {
            $mark = $sum->needs($s, $day);
            self::assertNotNull($mark, $s);
            $sum->build($s, $day, $mark);
            self::assertNull($sum->needs($s, $day), "$s is up to date");
            $this->assertMatches($sum, $s, $day);
        }
        self::assertSame(24, $this->traffic($day)['flow_records']);
        self::assertSame(900, $this->traffic($day)['coverage_gap_seconds'], 'overlapping gaps count once');

        // Late records for that day: every summary they touch is built again.
        $this->ingest(array_merge($this->f->flows($noon + 7200, 6), $this->f->processes($noon + 7200, 2)));
        $this->rollup();
        $late = new Summaries($this->pdo, -60);
        foreach (['daily_host_traffic', 'daily_host_destinations', 'daily_host_processes'] as $s) {
            $mark = $late->needs($s, $day);
            self::assertNotNull($mark, "$s after late records");
            $late->build($s, $day, $mark);
            $this->assertMatches($late, $s, $day);
        }
        self::assertNull($late->needs('daily_host_listeners', $day), 'untouched');
        self::assertSame(30, $this->traffic($day)['flow_records']);

        // The check does see a difference.
        $this->pdo->prepare('UPDATE daily_host_traffic SET bytes_sent = bytes_sent + 1 WHERE day = ? AND host_pk = ?')->execute([$day, $this->a['host_pk']]);
        self::assertGreaterThan(0, (new SummaryCheck($this->pdo))->compare('daily_host_traffic', $day, $late, $this->a['host_pk'])['differ']);
        // A batch that was still settling: build once more.
        self::assertStringEndsWith('~', (string) (new Summaries($this->pdo, 86_400))->needs('daily_host_processes', $day));
    }

    public function testRetentionDropsOnlySummarizedDaysAndClearsCommandLines_MS_DAT_02_MS_SEC_09(): void
    {
        $day = gmdate('Y-m-d', time() - 2 * 86_400);
        $noon = (float) strtotime($day . ' 12:00:00 UTC');
        $this->ingest($this->f->processes($noon, 5));
        $flags = fn (): int => $this->one('SELECT COUNT(*) FROM process_events WHERE agent_pk = ? AND has_command_line', [$this->a['agent_pk']]);
        self::assertGreaterThan(0, $flags());
        self::assertGreaterThan(0, TestDb::count($this->pdo, 'process_command_lines', $this->a['agent_pk']));

        $store = new PartitionStore($this->pdo);
        $bound = PartitionPlan::add('day', $day, 1);
        foreach (['process_events', 'process_command_lines'] as $t) {
            $store->split($t, 'datetime', [['name' => 'p_test', 'bound' => $bound]]);
        }
        $sum = new Summaries($this->pdo, -60);
        $ret = new Retention($this->pdo, $store, $sum);

        // Command lines go after 30 days, and their flag with them.
        $later = PartitionPlan::add('day', $day, 32);
        $dry = $ret->run($later, self::quiet(), true, null, ['process_command_lines']);
        self::assertGreaterThan(0, $dry['dropped'], 'a dry run says what it would drop');
        self::assertGreaterThan(0, $flags(), 'and drops nothing');
        $r = $ret->run($later, self::quiet(), false, null, ['process_command_lines', 'process_events']);
        self::assertSame([], $r['failed']);
        self::assertSame(0, TestDb::count($this->pdo, 'process_command_lines', $this->a['agent_pk']));
        self::assertSame(0, $flags());
        self::assertGreaterThan(0, TestDb::count($this->pdo, 'process_events', $this->a['agent_pk']), '90 days not over');

        // 90 days are over, but the day has no summary yet: kept.
        $old = PartitionPlan::add('day', $day, 95);
        $r = $ret->run($old, self::quiet(), false, null, ['process_events']);
        self::assertArrayHasKey('process_events', $r['held']);
        self::assertGreaterThan(0, TestDb::count($this->pdo, 'process_events', $this->a['agent_pk']));

        // Built, then dropped; the summary stays, and late records don't replace it.
        self::assertSame([], $sum->run(gmdate('Y-m-d'), self::quiet(), ['daily_host_processes'])['failed']);
        $rows = fn (): int => $this->one('SELECT COUNT(*) FROM daily_host_processes WHERE host_pk = ? AND day = ?', [$this->a['host_pk'], $day]);
        $before = $rows();
        self::assertGreaterThan(0, $before);
        $r = (new Retention($this->pdo, $store, new Summaries($this->pdo, -60)))->run($old, self::quiet(), false, null, ['process_events']);
        self::assertSame([], $r['held']);
        self::assertSame(0, TestDb::count($this->pdo, 'process_events', $this->a['agent_pk']));
        self::assertNotContains('p_test', array_column($store->tables()['process_events']['partitions'], 'name'));
        $this->ingest($this->f->processes($noon + 60, 1));
        self::assertNull((new Summaries($this->pdo, -60))->needs('daily_host_processes', $day), 'frozen');
        self::assertSame($before, $rows());
    }

    public function testDeleteRowsKeepsTheAuditLogTwoYears_MS_SEC_08(): void
    {
        $ins = $this->pdo->prepare("INSERT INTO audit_log (at, action, target_id) VALUES (?, 'test_retention', ?)");
        foreach ([729, 731] as $age) {
            $ins->execute([gmdate('Y-m-d 12:00:00', time() - $age * 86_400), $this->a['agent_id'] . $age]);
        }
        $left = fn (): int => $this->one("SELECT COUNT(*) FROM audit_log WHERE action = 'test_retention' AND target_id LIKE ?", [$this->a['agent_id'] . '%']);
        $ret = new Retention($this->pdo, new PartitionStore($this->pdo), new Summaries($this->pdo));
        // A policy edited by hand, and a test run with 5 days: still two years.
        $this->pdo->exec("UPDATE retention_policies SET keep_days = 5 WHERE table_name = 'audit_log'");
        try {
            $ret->run(gmdate('Y-m-d'), self::quiet(), false, 5, ['audit_log']);
        } finally {
            $this->pdo->exec("UPDATE retention_policies SET keep_days = 730 WHERE table_name = 'audit_log'");
        }
        self::assertSame(1, $left());
    }

    public function testAPolicyChangeIsAuditedAndARefusedOneChangesNothing_MS_SEC_08(): void
    {
        $store = new PartitionStore($this->pdo);
        $ret = new Retention($this->pdo, $store, new Summaries($this->pdo));
        self::assertSame(90, $ret->setPolicy('agent_status', 60, 'cli:test'));
        self::assertSame(60, $store->policies()['agent_status']['keep_days']);
        self::assertSame(1, $this->one("SELECT COUNT(*) FROM audit_log WHERE action = 'change_retention' AND target_id = 'agent_status' AND username = 'cli:test'", []));
        $ret->setPolicy('agent_status', 90, 'cli:test2');
        try {
            $ret->setPolicy('audit_log', 100, 'cli:test');
            self::fail('the audit log under 2 years');
        } catch (\InvalidArgumentException) {
            self::assertSame(730, $store->policies()['audit_log']['keep_days']);
        }
    }

    public function testAHostWithoutKeptInventorySaysSo_M_075(): void
    {
        $q = new HostQuery($this->pdo, Config::fromArray([]));
        $now = time();
        self::assertSame('No complete inventory snapshot from this host yet.', $q->inventoryMissing($this->a['host_pk'], $now));
        $this->pdo->prepare('UPDATE hosts SET last_inventory_at = ? WHERE id = ?')->execute(['2026-08-14 09:30:00', $this->a['host_pk']]);
        self::assertNull($q->latestInventory($this->a['host_pk']));
        self::assertSame('No inventory received in the last 90 days; last seen 2026-08-14 09:30 UTC.', $q->inventoryMissing($this->a['host_pk'], $now));
        // Retention that dropped more than the policy says: the range is what is really kept.
        $this->pdo->prepare("INSERT INTO job_state (name, value, updated_at) VALUES ('retention.kept_from.inventory_snapshots', ?, UTC_TIMESTAMP(6))")
            ->execute([gmdate('Y-m-d', $now - 5 * 86_400)]);
        try {
            self::assertStringStartsWith('No inventory received in the last 5 days;', $q->inventoryMissing($this->a['host_pk'], $now));
        } finally {
            $this->pdo->exec("DELETE FROM job_state WHERE name = 'retention.kept_from.inventory_snapshots'");
        }
    }

    public function testJobRunsAreRecordedAndACrashedOneIsClosed_MS_OPS_05(): void
    {
        JobRun::start($this->pdo, 'test_job');
        JobRun::start($this->pdo, 'test_job')->finish(true, ['made' => 3]);
        $s = $this->pdo->query("SELECT status FROM job_runs WHERE job = 'test_job' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame(['failed', 'ok'], $s);
    }

    private function assertMatches(Summaries $sum, string $summary, string $day): void
    {
        $d = (new SummaryCheck($this->pdo))->compare($summary, $day, $sum, $this->a['host_pk']);
        self::assertGreaterThan(0, $d['rows'], "$summary has rows");
        self::assertSame(0, $d['differ'], "$summary matches the detail");
    }

    /** @return array{flow_records: int, coverage_gap_seconds: int} */
    private function traffic(string $day): array
    {
        $s = $this->pdo->prepare('SELECT flow_records, coverage_gap_seconds FROM daily_host_traffic WHERE day = ? AND host_pk = ?');
        $s->execute([$day, $this->a['host_pk']]);
        return array_map('intval', $s->fetch());
    }

    private function rollup(): void
    {
        $job = new FlowRollup($this->pdo, -60);
        do {
            $r = $job->runOnce();
        } while ($r['batches'] > 0);
    }

    /** @param list<mixed> $args */
    private function one(string $sql, array $args): int
    {
        $s = $this->pdo->prepare($sql);
        $s->execute($args);
        return (int) $s->fetchColumn();
    }

    /** @param list<array<string, mixed>> $records */
    private function ingest(array $records): void
    {
        $gz = gzencode(RecordFactory::jsonl($records));
        $req = Request::forTest('POST', '/api/v1/ingest', [
            'Content-Type' => 'application/x-ndjson', 'Content-Encoding' => 'gzip',
            'Content-Length' => (string) strlen($gz), 'User-Agent' => 'aio-monitor-agent/0.5.0',
        ], $gz, $this->a['cert']);
        $agent = (new ClientCertAuth($this->pdo))->authenticate($req);
        self::assertSame(200, (new IngestService($this->pdo, Config::fromArray([])))->handle($req, $agent)->status);
    }
}
