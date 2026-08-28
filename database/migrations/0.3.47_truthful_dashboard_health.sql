-- T06 operational heartbeat storage. The table is telemetry-only: rerunning this
-- migration is safe. Forward recovery after a partial deployment is to rerun the
-- migration and then bin/cron.php; older application versions safely ignore it.
CREATE TABLE IF NOT EXISTS operational_heartbeats (
    name VARCHAR(64) PRIMARY KEY,
    status VARCHAR(24) NOT NULL,
    last_started_at DATETIME NOT NULL,
    last_succeeded_at DATETIME NULL,
    last_finished_at DATETIME NULL,
    duration_ms BIGINT NULL,
    error_count INT NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL
);
