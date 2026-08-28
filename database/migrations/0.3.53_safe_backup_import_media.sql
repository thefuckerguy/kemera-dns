-- T13: private backup cleanup, resumable legacy imports and durable media quotas.
--
-- The migration is additive and old application code ignores every new column
-- and table. Forward recovery is preferred: keep durable import checkpoints and
-- media reservations, redeploy the T13 code, then let the next request/cron run
-- reclaim expired leases and finish cleanup. Destructive rollback would discard
-- recovery evidence and is intentionally not provided.

ALTER TABLE backup_records ADD COLUMN cleanup_attempts INTEGER NOT NULL DEFAULT 0;
ALTER TABLE backup_records ADD COLUMN cleanup_error TEXT NULL;

ALTER TABLE legacy_imports ADD COLUMN import_mode VARCHAR(16) NULL;
ALTER TABLE legacy_imports ADD COLUMN phase VARCHAR(24) NULL;
ALTER TABLE legacy_imports ADD COLUMN checkpoint_json JSON NULL;
ALTER TABLE legacy_imports ADD COLUMN parameters_json JSON NULL;
ALTER TABLE legacy_imports ADD COLUMN lease_token VARCHAR(96) NULL;
ALTER TABLE legacy_imports ADD COLUMN lease_until DATETIME NULL;
ALTER TABLE legacy_imports ADD COLUMN attempts INTEGER NOT NULL DEFAULT 0;
ALTER TABLE legacy_imports ADD COLUMN started_at DATETIME NULL;
ALTER TABLE legacy_imports ADD COLUMN updated_at DATETIME NULL;
ALTER TABLE legacy_imports ADD COLUMN cleanup_status VARCHAR(24) NOT NULL DEFAULT 'pending';
ALTER TABLE legacy_imports ADD COLUMN cleanup_attempts INTEGER NOT NULL DEFAULT 0;
ALTER TABLE legacy_imports ADD COLUMN cleanup_error TEXT NULL;

CREATE INDEX idx_legacy_imports_recovery ON legacy_imports (status, lease_until, updated_at);

CREATE TABLE IF NOT EXISTS news_media_quota_locks (
    scope_key VARCHAR(96) PRIMARY KEY,
    updated_at DATETIME NOT NULL
);

CREATE TABLE IF NOT EXISTS news_media (
    filename VARCHAR(190) PRIMARY KEY,
    admin_id BIGINT UNSIGNED NULL,
    broadcast_id BIGINT UNSIGNED NULL,
    media_type VARCHAR(16) NOT NULL,
    size_bytes BIGINT NOT NULL,
    status VARCHAR(24) NOT NULL,
    lease_token VARCHAR(96) NULL,
    lease_until DATETIME NULL,
    cleanup_attempts INTEGER NOT NULL DEFAULT 0,
    cleanup_error TEXT NULL,
    created_at DATETIME NOT NULL,
    attached_at DATETIME NULL,
    updated_at DATETIME NOT NULL,
    FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE SET NULL,
    FOREIGN KEY (broadcast_id) REFERENCES broadcasts(id) ON DELETE SET NULL
);

CREATE INDEX idx_news_media_quota ON news_media (status, admin_id, created_at);
CREATE INDEX idx_news_media_cleanup ON news_media (status, lease_until, updated_at);
CREATE INDEX idx_news_media_broadcast ON news_media (broadcast_id);
