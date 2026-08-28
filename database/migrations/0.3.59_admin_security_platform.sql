-- T19: admin session registry, TOTP/recovery, audit read model and a
-- contract-only management API key lifecycle.
--
-- This migration is additive and shared by SQLite and MySQL/MariaDB. Existing
-- admin sessions are registered lazily after deploy, preserving a valid T05
-- session while making the database registry authoritative thereafter. Old
-- audit rows receive result=success and an empty correlation_id.
--
-- No management API route or plaintext key is created by this migration.
-- Forward recovery after a partial deploy: keep all tables and audit columns,
-- redeploy T19 and rerun this migration through UpdateService. Revoke rows in
-- admin_sessions/admin_mfa_methods/management_api_keys if credential state is
-- uncertain. Destructive rollback is intentionally omitted because it would
-- erase revocation and incident evidence.

CREATE TABLE IF NOT EXISTS admin_sessions (
    id VARCHAR(36) PRIMARY KEY,
    admin_id BIGINT UNSIGNED NOT NULL,
    session_id_hash VARCHAR(64) NOT NULL UNIQUE,
    created_at DATETIME NOT NULL,
    last_activity_at DATETIME NOT NULL,
    idle_expires_at DATETIME NOT NULL,
    absolute_expires_at DATETIME NOT NULL,
    ip_prefix VARCHAR(64) NULL,
    user_agent_label VARCHAR(80) NULL,
    user_agent_hash VARCHAR(64) NULL,
    revoked_at DATETIME NULL,
    revoke_reason VARCHAR(32) NULL,
    FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE CASCADE
);
CREATE INDEX idx_admin_sessions_admin_activity ON admin_sessions (admin_id, revoked_at, last_activity_at);
CREATE INDEX idx_admin_sessions_expiry ON admin_sessions (idle_expires_at, absolute_expires_at);

CREATE TABLE IF NOT EXISTS admin_mfa_methods (
    id VARCHAR(36) PRIMARY KEY,
    admin_id BIGINT UNSIGNED NOT NULL,
    method_type VARCHAR(16) NOT NULL,
    label VARCHAR(120) NOT NULL,
    status VARCHAR(16) NOT NULL,
    secret_ciphertext TEXT NULL,
    public_data TEXT NULL,
    credential_id_hash VARCHAR(64) NULL,
    last_used_counter BIGINT NULL,
    setup_expires_at DATETIME NULL,
    verified_at DATETIME NULL,
    revoked_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE CASCADE
);
CREATE INDEX idx_admin_mfa_admin_status ON admin_mfa_methods (admin_id, method_type, status);

CREATE TABLE IF NOT EXISTS admin_recovery_codes (
    id VARCHAR(36) PRIMARY KEY,
    admin_id BIGINT UNSIGNED NOT NULL,
    batch_id VARCHAR(36) NOT NULL,
    code_hash VARCHAR(255) NOT NULL,
    created_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    revoked_at DATETIME NULL,
    FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE CASCADE
);
CREATE INDEX idx_admin_recovery_active ON admin_recovery_codes (admin_id, used_at, revoked_at);

ALTER TABLE audit_log ADD COLUMN result VARCHAR(16) NOT NULL DEFAULT 'success';
ALTER TABLE audit_log ADD COLUMN correlation_id VARCHAR(64) NULL;
CREATE INDEX idx_audit_filters ON audit_log (result, action, created_at);
CREATE INDEX idx_audit_correlation ON audit_log (correlation_id);

CREATE TABLE IF NOT EXISTS management_api_keys (
    id VARCHAR(36) PRIMARY KEY,
    created_by_admin_id BIGINT UNSIGNED NULL,
    name VARCHAR(120) NOT NULL,
    api_version VARCHAR(8) NOT NULL,
    key_prefix VARCHAR(24) NOT NULL UNIQUE,
    key_hash VARCHAR(64) NOT NULL UNIQUE,
    scopes_json TEXT NOT NULL,
    status VARCHAR(16) NOT NULL,
    rate_limit_per_minute INTEGER NOT NULL,
    expires_at DATETIME NOT NULL,
    last_used_at DATETIME NULL,
    rotated_from_id VARCHAR(36) NULL,
    revoked_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    FOREIGN KEY (created_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL,
    FOREIGN KEY (rotated_from_id) REFERENCES management_api_keys(id) ON DELETE SET NULL
);
CREATE INDEX idx_management_api_keys_lifecycle ON management_api_keys (status, expires_at);

CREATE TABLE IF NOT EXISTS management_api_idempotency (
    api_key_id VARCHAR(36) NOT NULL,
    idempotency_key_hash VARCHAR(64) NOT NULL,
    request_hash VARCHAR(64) NOT NULL,
    state VARCHAR(16) NOT NULL,
    response_status INTEGER NULL,
    response_json TEXT NULL,
    lease_until DATETIME NULL,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (api_key_id, idempotency_key_hash),
    FOREIGN KEY (api_key_id) REFERENCES management_api_keys(id) ON DELETE CASCADE
);
CREATE INDEX idx_management_api_idempotency_expiry ON management_api_idempotency (expires_at);

CREATE TABLE IF NOT EXISTS management_api_rate_limits (
    api_key_id VARCHAR(36) NOT NULL,
    window_started_at DATETIME NOT NULL,
    window_expires_at DATETIME NOT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (api_key_id, window_started_at),
    FOREIGN KEY (api_key_id) REFERENCES management_api_keys(id) ON DELETE CASCADE
);
CREATE INDEX idx_management_api_rate_expiry ON management_api_rate_limits (window_expires_at);
