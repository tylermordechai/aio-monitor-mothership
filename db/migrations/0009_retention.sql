-- 0009_retention.sql (MS-DAT-02, MS-DAT-03, MS-SEC-08, MS-SEC-09; M-075, M-076)
--
-- Milestone 4: what the nightly partition, summary and retention jobs need.
--
-- - flow_conn_hourly is partitioned by day on `hour`, like net_flows, so it is
--   dropped by the day too, and no big DELETE runs on the hard drives. Its
--   primary key already holds `hour`. The table is rebuilt once here.
-- - summary_days: which daily_host_* table is built for which day, and from
--   which detail (source_mark: the newest batch of each source table). A day
--   whose detail has been dropped (detail_dropped_at) is never rebuilt: what
--   is left of its detail would give a smaller summary.
-- - hosts.last_inventory_at: the last complete inventory, kept after its rows
--   are dropped, for "no inventory received in the last N days; last seen ...".
-- - batch_pk keys, so "is there newer detail for this day" is an index read.

ALTER TABLE flow_conn_hourly
PARTITION BY RANGE COLUMNS (hour) (
    PARTITION p_start  VALUES LESS THAN ('2026-11-01 00:00:00'),
    PARTITION p_future VALUES LESS THAN (MAXVALUE)
);

CREATE TABLE summary_days (
    day                DATE            NOT NULL,
    summary            VARCHAR(64)     NOT NULL COMMENT 'the daily_host_* table',
    built_at           DATETIME(6)     NOT NULL,
    source_mark        VARCHAR(255)    NOT NULL COMMENT 'newest batch per source table when built',
    rows_written       BIGINT UNSIGNED NOT NULL,
    build_ms           INT UNSIGNED    NOT NULL,
    detail_dropped_at  DATETIME(6)     NULL COMMENT 'set by retention before it drops the detail, then never rebuilt',
    PRIMARY KEY (day, summary)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hosts
    ADD COLUMN last_inventory_at DATETIME(6) NULL COMMENT 'end of the last complete inventory snapshot, kept after retention (M-075)';

ALTER TABLE snap_udp_endpoints
    ADD KEY ix_sue_batch (batch_pk);

ALTER TABLE executable_sightings
    ADD KEY ix_exe_sight_batch (batch_pk);

INSERT INTO retention_policies (table_name, keep_days, method, partition_unit, note) VALUES
 ('flow_conn_hourly', 90,  'drop_partition', 'day', 'with net_flows'),
 ('job_runs',         90,  'delete_rows',    NULL,  'operations'),
 ('summary_days',     730, 'delete_rows',    NULL,  'with the summaries');
