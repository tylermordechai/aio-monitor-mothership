-- 0007_executable_sightings.sql (MS-ING-03, MS-ING-04, MS-DAT-05, M-073)
--
-- executables keeps one row per host and file version (M-014), updated in
-- place, so the records merged into a row left no (agent, seq, ts) of their
-- own. With two agents on one host (a reinstall gets a new agent ID and
-- starts its seq at 1 again, ingest-api.md §3.6) their records landed in the
-- other agent's row, uncounted by the real-agent reconcile (M-072).
--
-- One row per executable record, keyed like every other record table, so:
-- - a resend is a duplicate on this key, as everywhere else (M-005);
-- - tools/reconcile.php --agent finds every executable record's seq;
-- - which agent saw a file version, and when, is kept.
-- No foreign key: partitioned InnoDB tables can't have one. executable_id is
-- executables.id at the time of the record.

CREATE TABLE executable_sightings (
    agent_pk       INT UNSIGNED    NOT NULL,
    host_pk        INT UNSIGNED    NOT NULL,
    seq            BIGINT UNSIGNED NOT NULL,
    ts             DATETIME(6)     NOT NULL,
    batch_pk       BIGINT UNSIGNED NOT NULL,
    executable_id  BIGINT UNSIGNED NOT NULL COMMENT 'executables.id',
    PRIMARY KEY (agent_pk, seq, ts),
    KEY ix_exe_sight_exe (executable_id, ts),
    KEY ix_exe_sight_host_ts (host_pk, ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
PARTITION BY RANGE COLUMNS (ts) (
    PARTITION p_start  VALUES LESS THAN ('2026-11-01 00:00:00'),
    PARTITION p_future VALUES LESS THAN (MAXVALUE)
);

INSERT INTO retention_policies (table_name, keep_days, method, partition_unit, note) VALUES
 ('executable_sightings', 90, 'drop_partition', 'day', 'detail 90 days, like process_events (M-073)');
