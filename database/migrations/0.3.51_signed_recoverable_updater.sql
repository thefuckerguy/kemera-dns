-- T11 signed and recoverable updater state.
--
-- The migration is additive and portable across SQLite/MySQL/MariaDB. Existing
-- app_updates rows remain valid with recovery_state=none. The singleton claim
-- is created only while an install runs. There is intentionally no destructive
-- rollback: if code deployment is interrupted, keep these columns/table,
-- restore or forward-deploy the T11 code, then follow docs/UPDATE_RECOVERY.md.

ALTER TABLE app_updates ADD COLUMN release_key_id VARCHAR(96) NULL;
ALTER TABLE app_updates ADD COLUMN payload_sha256 VARCHAR(64) NULL;
ALTER TABLE app_updates ADD COLUMN phase VARCHAR(190) NULL;
ALTER TABLE app_updates ADD COLUMN recovery_state VARCHAR(32) NOT NULL DEFAULT 'none';
ALTER TABLE app_updates ADD COLUMN recovery_artifact TEXT NULL;

CREATE TABLE IF NOT EXISTS update_install_claims (
    lock_name VARCHAR(32) PRIMARY KEY,
    owner_token VARCHAR(96) NOT NULL,
    update_id BIGINT NOT NULL,
    phase VARCHAR(190) NOT NULL,
    lease_until DATETIME NOT NULL,
    acquired_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
);

CREATE INDEX idx_update_claim_lease ON update_install_claims (lease_until);
