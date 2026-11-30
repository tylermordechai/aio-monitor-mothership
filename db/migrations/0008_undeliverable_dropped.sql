-- 0008_undeliverable_dropped.sql (MS-ING-12, MS-UI-01, M-074; corrects 0006, M-063)
--
-- The heartbeat field names are the agent's (owner, 2026-11-30): the agent
-- sends queue.undeliverable_records (lines kept in its undeliverable file
-- since install) and queue.undeliverable_dropped (lines dropped since install
-- because that file was full). queue.undeliverable_bytes, the mothership's
-- proposal in v1.1, is never sent, so its column only ever held test values;
-- it becomes queue_undeliverable_dropped and starts empty.
--
-- agents is small, so a plain ALTER is fine.

ALTER TABLE agents
    CHANGE COLUMN queue_undeliverable_bytes queue_undeliverable_dropped BIGINT UNSIGNED NULL
        COMMENT 'heartbeat queue.undeliverable_dropped (v1.1, M-074)';

UPDATE agents SET queue_undeliverable_dropped = NULL;
