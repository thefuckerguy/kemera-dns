CREATE TABLE IF NOT EXISTS backup_records (
    id VARCHAR(36) PRIMARY KEY,
    backup_type VARCHAR(24) NOT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'created',
    filename VARCHAR(255) NOT NULL,
    storage_path TEXT NULL,
    size_bytes BIGINT NOT NULL DEFAULT 0,
    sha256 VARCHAR(64) NOT NULL,
    telegram_chat_id VARCHAR(64) NULL,
    telegram_message_id BIGINT NULL,
    error_message TEXT NULL,
    created_by_admin_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    sent_at DATETIME NULL,
    FOREIGN KEY (created_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS legacy_imports (
    id VARCHAR(36) PRIMARY KEY,
    admin_id BIGINT UNSIGNED NULL,
    source_hash VARCHAR(64) NOT NULL UNIQUE,
    archive_name VARCHAR(255) NOT NULL,
    archive_path TEXT NULL,
    database_path TEXT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'analyzed',
    selected_plan_id BIGINT UNSIGNED NULL,
    summary_json TEXT NULL,
    result_json TEXT NULL,
    error_message TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at DATETIME NULL,
    FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE SET NULL,
    FOREIGN KEY (selected_plan_id) REFERENCES plans(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS legacy_import_users (
    import_id VARCHAR(36) NOT NULL,
    telegram_id BIGINT NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    plan_id BIGINT UNSIGNED NOT NULL,
    subscription_id BIGINT UNSIGNED NULL,
    outcome VARCHAR(32) NOT NULL,
    balance_imported DECIMAL(14,2) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (import_id, telegram_id),
    FOREIGN KEY (import_id) REFERENCES legacy_imports(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE RESTRICT,
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS legacy_referral_accruals (
    import_id VARCHAR(36) NOT NULL,
    source_row_id BIGINT NOT NULL,
    partner_user_id BIGINT UNSIGNED NOT NULL,
    payer_user_id BIGINT UNSIGNED NULL,
    payer_telegram_id BIGINT NULL,
    payment_id VARCHAR(190) NULL,
    amount_rub DECIMAL(14,2) NOT NULL DEFAULT 0,
    commission_percent DECIMAL(5,2) NOT NULL DEFAULT 0,
    bonus_rub DECIMAL(14,2) NOT NULL DEFAULT 0,
    comment TEXT NULL,
    accrued_at DATETIME NULL,
    PRIMARY KEY (import_id, source_row_id),
    FOREIGN KEY (import_id) REFERENCES legacy_imports(id) ON DELETE CASCADE,
    FOREIGN KEY (partner_user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (payer_user_id) REFERENCES users(id) ON DELETE SET NULL
);

CREATE INDEX idx_backup_records_created ON backup_records(created_at);
CREATE INDEX idx_legacy_imports_created ON legacy_imports(created_at);
CREATE INDEX idx_legacy_accrual_partner ON legacy_referral_accruals(partner_user_id, accrued_at);
