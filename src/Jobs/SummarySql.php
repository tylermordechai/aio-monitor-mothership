<?php

declare(strict_types=1);

namespace Aio\Jobs;

/**
 * The GROUP BY behind each daily_host_* table (MS-DAT-03, M-077). No input:
 * fixed SQL with two parameters (day start, next day start) per span.
 *
 * fromStored() is what the nightly job stores. fromDetail() is the same
 * figure worked out from the agents' own records, for the gate's
 * summary-check: the two flow summaries are then computed from net_flows
 * itself, not from the hourly roll-up.
 */
final class SummarySql
{
    private const COLUMNS = [
        'daily_host_destinations' => ['host_pk', 'dest_hash', 'proto', 'direction', 'remote_ip', 'remote_addr', 'remote_port', 'process_name', 'connections', 'bytes_sent', 'bytes_recv', 'first_seen', 'last_seen'],
        'daily_host_traffic' => ['host_pk', 'flow_records', 'connections', 'distinct_remote_ips', 'bytes_sent', 'bytes_recv'],
        'daily_host_listeners' => ['host_pk', 'proto', 'local_addr', 'local_port', 'process_name', 'app_name', 'first_seen', 'last_seen'],
        'daily_host_processes' => ['host_pk', 'exe_hash', 'exe', '`user`', 'starts', 'first_seen', 'last_seen'],
        'daily_host_executables' => ['host_pk', 'sha256', 'path', 'sig_status', 'sig_signer'],
        'daily_host_inventory_changes' => ['host_pk', 'kind', '`change`', 'changes'],
    ];

    /** @return list<string> */
    public static function columns(string $summary): array
    {
        return self::COLUMNS[$summary];
    }

    /** How many (day start, next day start) pairs the queries take. */
    public static function spans(string $summary): int
    {
        return $summary === 'daily_host_listeners' ? 2 : 1;
    }

    public static function fromStored(string $summary): string
    {
        return match ($summary) {
            'daily_host_destinations' => self::destinations('SELECT * FROM flow_conn_hourly WHERE hour >= ? AND hour < ?'),
            'daily_host_traffic' => self::traffic('SELECT * FROM flow_conn_hourly WHERE hour >= ? AND hour < ?'),
            // Both protocols, as on the host page's Listening tab.
            'daily_host_listeners' => "SELECT host_pk, proto, local_addr, local_port, pname AS process_name, MAX(app_name) AS app_name, MIN(ts) AS first_seen, MAX(ts) AS last_seen
                FROM (SELECT host_pk, _utf8mb4'tcp' COLLATE utf8mb4_unicode_ci AS proto, local_addr, local_port, COALESCE(process_name, '') AS pname, app_name, ts FROM snap_listeners WHERE ts >= ? AND ts < ?
                      UNION ALL
                      SELECT host_pk, _utf8mb4'udp' COLLATE utf8mb4_unicode_ci AS proto, local_addr, local_port, COALESCE(process_name, '') AS pname, app_name, ts FROM snap_udp_endpoints WHERE ts >= ? AND ts < ?) l
                GROUP BY host_pk, proto, local_addr, local_port, pname",
            // Started that day, or already running when the agent started (starts 0).
            'daily_host_processes' => "SELECT host_pk, UNHEX(SHA2(CONCAT(LOWER(exe0), '|', COALESCE(user0, '')), 256)) AS exe_hash, MAX(exe0) AS exe, MAX(user0) AS `user`,
                       SUM(record_type = 'process_start') AS starts, MIN(ts) AS first_seen, MAX(ts) AS last_seen
                FROM (SELECT host_pk, COALESCE(exe, process_name, 'unknown') AS exe0, `user` AS user0, record_type, ts FROM process_events
                       WHERE ts >= ? AND ts < ? AND record_type IN ('process_start', 'process_snapshot')) p
                GROUP BY host_pk, exe_hash",
            // A file that couldn't be hashed has no SHA-256 and isn't listed.
            'daily_host_executables' => 'SELECT s.host_pk, e.sha256, MAX(e.path) AS path, MAX(e.sig_status) AS sig_status, MAX(e.sig_signer) AS sig_signer
                FROM executable_sightings s JOIN executables e ON e.id = s.executable_id
                WHERE s.ts >= ? AND s.ts < ? AND e.sha256 IS NOT NULL
                GROUP BY s.host_pk, e.sha256',
            'daily_host_inventory_changes' => 'SELECT host_pk, kind, `change`, COUNT(*) AS changes FROM inventory_changes
                WHERE ts >= ? AND ts < ? GROUP BY host_pk, kind, `change`',
            default => throw new \InvalidArgumentException("unknown summary $summary"),
        };
    }

    public static function fromDetail(string $summary): string
    {
        // D-016: one row per hour and connection, as the roll-up makes them.
        $hourly = "SELECT host_pk, flow_key, MAX(proto) AS proto, MAX(direction) AS direction, MAX(remote_ip) AS remote_ip, MAX(remote_addr) AS remote_addr,
                          MAX(remote_port) AS remote_port, MAX(process_name) AS process_name, COUNT(*) AS windows,
                          COALESCE(SUM(bytes_sent), 0) AS bytes_sent, COALESCE(SUM(bytes_recv), 0) AS bytes_recv,
                          MIN(COALESCE(first_seen, window_start)) AS first_seen, MAX(COALESCE(last_seen, window_end)) AS last_seen
                     FROM net_flows WHERE ts >= ? AND ts < ?
                    GROUP BY host_pk, DATE_FORMAT(ts, '%Y-%m-%d %H'), flow_key";
        return match ($summary) {
            'daily_host_destinations' => self::destinations($hourly),
            'daily_host_traffic' => self::traffic($hourly),
            default => self::fromStored($summary),
        };
    }

    private static function destinations(string $flows): string
    {
        return "SELECT host_pk, UNHEX(MD5(CONCAT_WS('|', proto, remote_addr, remote_port, direction, COALESCE(process_name, '')))) AS dest_hash,
                       MAX(proto) AS proto, MAX(direction) AS direction, MAX(remote_ip) AS remote_ip, MAX(remote_addr) AS remote_addr, MAX(remote_port) AS remote_port,
                       MAX(process_name) AS process_name, COUNT(DISTINCT flow_key) AS connections, SUM(bytes_sent) AS bytes_sent, SUM(bytes_recv) AS bytes_recv,
                       MIN(first_seen) AS first_seen, MAX(last_seen) AS last_seen
                  FROM ($flows) f GROUP BY host_pk, dest_hash";
    }

    private static function traffic(string $flows): string
    {
        return "SELECT host_pk, SUM(windows) AS flow_records, COUNT(DISTINCT flow_key) AS connections, COUNT(DISTINCT remote_addr) AS distinct_remote_ips,
                       SUM(bytes_sent) AS bytes_sent, SUM(bytes_recv) AS bytes_recv
                  FROM ($flows) f GROUP BY host_pk";
    }
}
