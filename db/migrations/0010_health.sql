-- 0010_health.sql (MS-OPS-05, MS-OPS-06; M-075, M-079)
--
-- The health checks' latest results, one row per check, written every minute
-- by tools/jobs/health.php (aio_maint) and read by the dashboard. `since` is
-- when the state last changed. A problem is also an alert under the rule
-- below; the alert closes when the check clears.

CREATE TABLE health_checks (
    name        VARCHAR(64)   NOT NULL PRIMARY KEY,
    state       ENUM('ok','warn','fail','na') NOT NULL,
    message     VARCHAR(500)  NOT NULL,
    since       DATETIME(6)   NOT NULL,
    checked_at  DATETIME(6)   NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO alert_rules (code, name, default_severity, enabled, params) VALUES
 ('MS-OPS-06', 'Mothership health', 'high', TRUE, '{}');
