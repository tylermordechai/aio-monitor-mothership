<?php

declare(strict_types=1);

namespace Aio\Health;

use Aio\Config;
use Aio\Jobs\Partitions;
use Aio\Jobs\PartitionStore;
use Aio\Pki\CrlTrigger;
use PDO;

/**
 * Measures everything the health page shows (MS-OPS-05, M-079) and judges it
 * with HealthRules. Reads only. Run as root by tools/jobs/health.php: the
 * server certificates are in a root-only directory; no key is read.
 *
 * One check that can't be measured is that check's failure, never the end of
 * the others. Without a database, the database check fails and the checks
 * that need it are left out.
 */
final class HealthChecks
{
    /** Check => title on the Health page. */
    public const TITLES = [
        'disk' => 'Disk space',
        'database' => 'Database',
        'ingest_rate' => 'Ingest: data arriving',
        'ingest_errors' => 'Ingest: errors',
        'quarantine' => 'Quarantine',
        'job_summaries' => 'Nightly summaries',
        'job_partitions' => 'Nightly partitions',
        'job_retention' => 'Nightly retention',
        'job_flow_rollup' => 'Connections per hour',
        'partitions_ahead' => 'Partitions ahead',
        'certificates' => 'Certificates',
        'crl' => 'Revocation list',
        'reboot' => 'Pending reboot',
        'enrichment' => 'Enrichment',
    ];

    public function __construct(private readonly Config $config)
    {
    }

    /** @return array<string, array{state: string, message: string}> */
    public function run(?PDO $pdo, ?string $dbError, int $now): array
    {
        $c = $this->config;
        $h = static fn (string $k): int => $c->int('health', $k);
        $out = [
            'disk' => self::safe(fn () => HealthRules::disk(self::freePercent($c->string('ingest', 'disk_path')), $h('disk_warn_free_percent'), $h('disk_fail_free_percent'))),
            'database' => HealthRules::database($dbError),
            'certificates' => self::safe(fn () => HealthRules::certificates($this->certExpiries(), $now, $h('cert_warn_days'))),
            'crl' => self::safe(function () use ($c, $now): array {
                $s = CrlTrigger::fromConfig($c)->status($now);
                return HealthRules::crl($s['state'], $s['message']);
            }),
            'reboot' => HealthRules::reboot(is_file($c->string('health', 'reboot_file'))),
            'enrichment' => ['state' => 'na', 'message' => 'Not built yet (milestone 6).'],
        ];
        if ($pdo !== null) {
            $out['ingest_rate'] = self::safe(fn () => $this->ingestRate($pdo));
            $out['ingest_errors'] = self::safe(function () use ($pdo, $h): array {
                $r = $this->row($pdo, 'SELECT COUNT(*) AS n, COALESCE(SUM(http_status <> 200), 0) AS bad FROM ingest_batches WHERE received_at >= UTC_TIMESTAMP(6) - INTERVAL ? SECOND', [$h('ingest_error_window_s')]);
                return HealthRules::ingestErrors((int) $r['n'], (int) $r['bad'], (float) $h('ingest_error_warn_percent'), $h('ingest_error_min_requests'));
            });
            $out['quarantine'] = self::safe(function () use ($pdo, $h): array {
                $w = $h('quarantine_window_s');
                // received_day first, so only the newest partitions are read.
                $r = $this->row($pdo, 'SELECT COUNT(*) AS n FROM quarantine WHERE received_day >= DATE(UTC_TIMESTAMP(6) - INTERVAL ? SECOND) AND received_at >= UTC_TIMESTAMP(6) - INTERVAL ? SECOND', [$w, $w]);
                return HealthRules::quarantine((int) $r['n'], $w);
            });
            foreach (['summaries' => 'The nightly summary job', 'partitions' => 'The partition job', 'retention' => 'The retention job'] as $job => $what) {
                $out["job_$job"] = self::safe(function () use ($pdo, $job, $what, $h): array {
                    $r = $this->row($pdo, "SELECT (SELECT status FROM job_runs WHERE job = ? AND status <> 'running' ORDER BY started_at DESC, id DESC LIMIT 1) AS last,
                            (SELECT TIMESTAMPDIFF(SECOND, MAX(finished_at), UTC_TIMESTAMP(6)) FROM job_runs WHERE job = ? AND status = 'ok') AS age", [$job, $job]);
                    return HealthRules::job($what, $r['last'], $r['age'] === null ? null : max(0, (int) $r['age']), $h('nightly_max_age_s'));
                });
            }
            $out['job_flow_rollup'] = self::safe(function () use ($pdo, $h): array {
                $r = $this->row($pdo, "SELECT MAX(TIMESTAMPDIFF(SECOND, updated_at, UTC_TIMESTAMP(6))) AS age FROM job_state WHERE name = 'flow_rollup.ran_at'", []);
                return HealthRules::job('The connections-per-hour job', null, $r['age'] === null ? null : max(0, (int) $r['age']), $h('rollup_max_age_s'));
            });
            $out['partitions_ahead'] = self::safe(fn () => HealthRules::partitionsAhead(
                (new Partitions(new PartitionStore($pdo)))->ahead(gmdate('Y-m-d', $now)),
                $h('partitions_warn_below'),
                $h('partitions_fail_below'),
                $h('partition_months_warn_below'),
            ));
        }
        return array_intersect_key(array_replace(self::TITLES, $out), $out);
    }

    /** Agents with several heartbeats in the window, and batches stored in it. @return array{state: string, message: string} */
    private function ingestRate(PDO $pdo): array
    {
        $quiet = $this->config->int('health', 'ingest_quiet_s');
        // Several, so an agent that has only just started isn't counted.
        $a = $this->row($pdo, "SELECT COUNT(*) AS n FROM (SELECT hb.agent_pk FROM agent_heartbeats hb JOIN agents a ON a.id = hb.agent_pk
                WHERE hb.received_at >= UTC_TIMESTAMP(6) - INTERVAL ? SECOND AND a.status = 'active'
                GROUP BY hb.agent_pk HAVING COUNT(*) >= ? AND MAX(hb.received_at) >= UTC_TIMESTAMP(6) - INTERVAL 300 SECOND) q", [$quiet, $this->config->int('health', 'ingest_min_heartbeats')]);
        $b = $this->row($pdo, 'SELECT COUNT(*) AS n FROM ingest_batches WHERE received_at >= UTC_TIMESTAMP(6) - INTERVAL ? SECOND AND http_status = 200', [$quiet]);
        return HealthRules::ingestRate((int) $a['n'], (int) $b['n'], $quiet);
    }

    /** @return array<string, ?int> */
    private function certExpiries(): array
    {
        $out = [];
        foreach ((array) $this->config->get('health', 'cert_files') as $name => $file) {
            $pem = @file_get_contents((string) $file);
            $x = $pem === false ? false : @openssl_x509_parse($pem);
            $out[(string) $name] = is_array($x) && isset($x['validTo_time_t']) ? (int) $x['validTo_time_t'] : null;
        }
        return $out;
    }

    private static function freePercent(string $path): ?float
    {
        $total = @disk_total_space($path);
        $free = @disk_free_space($path);
        return $total === false || $free === false || $total <= 0 ? null : 100 * $free / $total;
    }

    /**
     * @param list<int|string> $args
     * @return array<string, mixed>
     */
    private function row(PDO $pdo, string $sql, array $args): array
    {
        $s = $pdo->prepare($sql);
        foreach ($args as $i => $v) {
            $s->bindValue($i + 1, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $s->execute();
        $r = $s->fetch();
        return is_array($r) ? $r : [];
    }

    /**
     * @param callable(): array{state: string, message: string} $f
     * @return array{state: string, message: string}
     */
    private static function safe(callable $f): array
    {
        try {
            return $f();
        } catch (\Throwable $e) {
            error_log('aio health: ' . $e->getMessage());
            return ['state' => 'fail', 'message' => 'This check could not be made; see the health job\'s log.'];
        }
    }
}
