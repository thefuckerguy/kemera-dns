SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS admins (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(64) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    display_name VARCHAR(120) NOT NULL,
    telegram_id BIGINT NULL,
    role ENUM('owner', 'operator') NOT NULL DEFAULT 'operator',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    last_login_at DATETIME NULL,
    auth_epoch BIGINT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_admins_telegram_id (telegram_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admin_permissions (
    admin_id BIGINT UNSIGNED NOT NULL,
    section_key VARCHAR(32) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (admin_id, section_key),
    CONSTRAINT fk_admin_permission_admin FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admin_sessions (
    id VARCHAR(36) PRIMARY KEY,
    admin_id BIGINT UNSIGNED NOT NULL,
    session_id_hash CHAR(64) NOT NULL UNIQUE,
    created_at DATETIME NOT NULL,
    last_activity_at DATETIME NOT NULL,
    idle_expires_at DATETIME NOT NULL,
    absolute_expires_at DATETIME NOT NULL,
    ip_prefix VARCHAR(64) NULL,
    user_agent_label VARCHAR(80) NULL,
    user_agent_hash CHAR(64) NULL,
    revoked_at DATETIME NULL,
    revoke_reason VARCHAR(32) NULL,
    INDEX idx_admin_sessions_admin_activity (admin_id, revoked_at, last_activity_at),
    INDEX idx_admin_sessions_expiry (idle_expires_at, absolute_expires_at),
    CONSTRAINT fk_admin_sessions_admin FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admin_mfa_methods (
    id VARCHAR(36) PRIMARY KEY,
    admin_id BIGINT UNSIGNED NOT NULL,
    method_type VARCHAR(16) NOT NULL,
    label VARCHAR(120) NOT NULL,
    status VARCHAR(16) NOT NULL,
    secret_ciphertext TEXT NULL,
    public_data TEXT NULL,
    credential_id_hash CHAR(64) NULL,
    last_used_counter BIGINT NULL,
    setup_expires_at DATETIME NULL,
    verified_at DATETIME NULL,
    revoked_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    INDEX idx_admin_mfa_admin_status (admin_id, method_type, status),
    CONSTRAINT fk_admin_mfa_admin FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admin_recovery_codes (
    id VARCHAR(36) PRIMARY KEY,
    admin_id BIGINT UNSIGNED NOT NULL,
    batch_id VARCHAR(36) NOT NULL,
    code_hash VARCHAR(255) NOT NULL,
    created_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    revoked_at DATETIME NULL,
    INDEX idx_admin_recovery_active (admin_id, used_at, revoked_at),
    CONSTRAINT fk_admin_recovery_admin FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS management_api_keys (
    id VARCHAR(36) PRIMARY KEY,
    created_by_admin_id BIGINT UNSIGNED NULL,
    name VARCHAR(120) NOT NULL,
    api_version VARCHAR(8) NOT NULL,
    key_prefix VARCHAR(24) NOT NULL UNIQUE,
    key_hash CHAR(64) NOT NULL UNIQUE,
    scopes_json TEXT NOT NULL,
    status VARCHAR(16) NOT NULL,
    rate_limit_per_minute INT UNSIGNED NOT NULL,
    expires_at DATETIME NOT NULL,
    last_used_at DATETIME NULL,
    rotated_from_id VARCHAR(36) NULL,
    revoked_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    INDEX idx_management_api_keys_lifecycle (status, expires_at),
    CONSTRAINT fk_management_api_key_admin FOREIGN KEY (created_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL,
    CONSTRAINT fk_management_api_key_rotation FOREIGN KEY (rotated_from_id) REFERENCES management_api_keys(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS management_api_idempotency (
    api_key_id VARCHAR(36) NOT NULL,
    idempotency_key_hash CHAR(64) NOT NULL,
    request_hash CHAR(64) NOT NULL,
    state VARCHAR(16) NOT NULL,
    response_status INT NULL,
    response_json TEXT NULL,
    lease_until DATETIME NULL,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (api_key_id, idempotency_key_hash),
    INDEX idx_management_api_idempotency_expiry (expires_at),
    CONSTRAINT fk_management_api_idempotency_key FOREIGN KEY (api_key_id) REFERENCES management_api_keys(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS management_api_rate_limits (
    api_key_id VARCHAR(36) NOT NULL,
    window_started_at DATETIME NOT NULL,
    window_expires_at DATETIME NOT NULL,
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (api_key_id, window_started_at),
    INDEX idx_management_api_rate_expiry (window_expires_at),
    CONSTRAINT fk_management_api_rate_key FOREIGN KEY (api_key_id) REFERENCES management_api_keys(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS support_faq_categories (
    code VARCHAR(32) PRIMARY KEY,
    title VARCHAR(190) NOT NULL,
    sort_order INT NOT NULL DEFAULT 100,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS support_faq_items (
    code VARCHAR(32) PRIMARY KEY,
    category_code VARCHAR(32) NOT NULL,
    question VARCHAR(255) NOT NULL,
    answer TEXT NOT NULL,
    sort_order INT NOT NULL DEFAULT 100,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_faq_category_order (category_code, sort_order),
    CONSTRAINT fk_faq_item_category FOREIGN KEY (category_code) REFERENCES support_faq_categories(code) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bot_menu_buttons (
    id CHAR(36) PRIMARY KEY,
    menu_type ENUM('inline','reply') NOT NULL,
    `row_number` INT UNSIGNED NOT NULL DEFAULT 1,
    `column_number` INT UNSIGNED NOT NULL DEFAULT 1,
    label VARCHAR(64) NOT NULL,
    emoji VARCHAR(16) NULL,
    custom_emoji_id VARCHAR(64) NULL,
    button_style ENUM('default','primary','success','danger') NOT NULL DEFAULT 'default',
    action_type ENUM('callback','url') NOT NULL DEFAULT 'callback',
    action_value VARCHAR(700) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_bot_menu_order (menu_type, `row_number`, `column_number`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE IF NOT EXISTS users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    telegram_id BIGINT NOT NULL UNIQUE,
    username VARCHAR(64) NULL,
    first_name VARCHAR(120) NULL,
    last_name VARCHAR(120) NULL,
    email VARCHAR(190) NULL,
    receipt_email VARCHAR(190) NULL,
    email_verified_at DATETIME NULL,
    tag VARCHAR(120) NULL,
    language_code VARCHAR(12) NULL,
    bot_state VARCHAR(64) NULL,
    bot_state_data JSON NULL,
    is_blocked TINYINT(1) NOT NULL DEFAULT 0,
    auth_epoch BIGINT UNSIGNED NOT NULL DEFAULT 0,
    last_seen_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_users_email (email),
    INDEX idx_users_last_seen (last_seen_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bot_access_checks (
    user_id BIGINT UNSIGNED PRIMARY KEY,
    gate_hash CHAR(64) NOT NULL,
    captcha_token VARCHAR(32) NULL,
    captcha_answer_hash CHAR(64) NULL,
    captcha_question VARCHAR(64) NULL,
    captcha_options_json JSON NULL,
    captcha_expires_at DATETIME NULL,
    captcha_failed_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    captcha_locked_until DATETIME NULL,
    captcha_passed_at DATETIME NULL,
    subscription_passed_at DATETIME NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_bot_access_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS plans (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(64) NOT NULL UNIQUE,
    name VARCHAR(120) NOT NULL,
    description TEXT NULL,
    duration_days INT UNSIGNED NOT NULL,
    price_rub DECIMAL(12,2) NOT NULL DEFAULT 0,
    price_crypto DECIMAL(20,8) NOT NULL DEFAULT 0,
    crypto_asset VARCHAR(16) NOT NULL DEFAULT 'USDT',
    device_limit SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    traffic_gb INT UNSIGNED NOT NULL DEFAULT 0,
    device_addon_enabled TINYINT(1) NOT NULL DEFAULT 0,
    device_price_rub DECIMAL(12,2) NOT NULL DEFAULT 0,
    device_price_crypto DECIMAL(20,8) NOT NULL DEFAULT 0,
    traffic_addon_enabled TINYINT(1) NOT NULL DEFAULT 0,
    traffic_package_gb INT UNSIGNED NOT NULL DEFAULT 0,
    traffic_price_rub DECIMAL(12,2) NOT NULL DEFAULT 0,
    traffic_price_crypto DECIMAL(20,8) NOT NULL DEFAULT 0,
    traffic_reset_enabled TINYINT(1) NOT NULL DEFAULT 0,
    traffic_reset_price_rub DECIMAL(12,2) NOT NULL DEFAULT 0,
    traffic_reset_price_crypto DECIMAL(20,8) NOT NULL DEFAULT 0,
    auto_traffic_reset TINYINT(1) NOT NULL DEFAULT 0,
    traffic_reset_interval_days SMALLINT UNSIGNED NOT NULL DEFAULT 30,
    auto_demo_enabled TINYINT(1) NOT NULL DEFAULT 0,
    demo_duration_days SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    show_keys TINYINT(1) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    sort_order INT NOT NULL DEFAULT 100,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_plans_active_sort (is_active, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS subscription_notes (
    id CHAR(36) PRIMARY KEY,
    plan_id BIGINT UNSIGNED NULL,
    title VARCHAR(160) NOT NULL,
    body TEXT NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    sort_order INT NOT NULL DEFAULT 100,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_subscription_notes_plan_active (plan_id, is_active, sort_order),
    CONSTRAINT fk_subscription_note_plan FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS plan_periods (
    period_key CHAR(36) PRIMARY KEY,
    plan_id BIGINT UNSIGNED NOT NULL,
    period_type ENUM('purchase','renewal') NOT NULL,
    duration_days INT UNSIGNED NOT NULL,
    price_rub DECIMAL(12,2) NOT NULL DEFAULT 0,
    price_crypto DECIMAL(20,8) NOT NULL DEFAULT 0,
    crypto_asset VARCHAR(16) NOT NULL DEFAULT 'USDT',
    is_free TINYINT(1) NOT NULL DEFAULT 0,
    sort_order INT NOT NULL DEFAULT 100,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_plan_period_duration (plan_id, period_type, duration_days),
    INDEX idx_plan_periods_plan_type (plan_id, period_type, is_active, sort_order),
    CONSTRAINT fk_plan_periods_plan FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vpn_nodes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    base_url VARCHAR(500) NOT NULL,
    api_mode ENUM('auto', 'token', 'login') NOT NULL DEFAULT 'auto',
    api_token_encrypted TEXT NULL,
    username_encrypted TEXT NULL,
    password_encrypted TEXT NULL,
    credential_authority VARCHAR(500) NULL,
    auth_state VARCHAR(32) NOT NULL DEFAULT 'ready',
    security_revision BIGINT UNSIGNED NOT NULL DEFAULT 0,
    subscription_url_template VARCHAR(700) NULL,
    verify_tls TINYINT(1) NOT NULL DEFAULT 1,
    tls_ca_file VARCHAR(255) NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    last_check_status VARCHAR(32) NULL,
    last_check_message TEXT NULL,
    last_checked_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vpn_node_settings (
    node_id BIGINT UNSIGNED PRIMARY KEY,
    vpn_flow VARCHAR(64) NOT NULL DEFAULT '',
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_vpn_node_settings_node FOREIGN KEY (node_id) REFERENCES vpn_nodes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vpn_inbounds (
    node_id BIGINT UNSIGNED NOT NULL,
    inbound_id BIGINT NOT NULL,
    source_name VARCHAR(255) NOT NULL,
    display_name VARCHAR(255) NULL,
    protocol VARCHAR(32) NOT NULL,
    port INT NOT NULL DEFAULT 0,
    is_available TINYINT(1) NOT NULL DEFAULT 1,
    last_seen_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (node_id, inbound_id),
    CONSTRAINT fk_vpn_inbounds_node FOREIGN KEY (node_id) REFERENCES vpn_nodes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vpn_inbound_order (
    node_id BIGINT UNSIGNED NOT NULL,
    inbound_id BIGINT NOT NULL,
    sort_order INT NOT NULL DEFAULT 100,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (node_id, inbound_id),
    CONSTRAINT fk_vpn_inbound_order_inbound FOREIGN KEY (node_id, inbound_id) REFERENCES vpn_inbounds(node_id, inbound_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS referral_campaigns (
    id CHAR(36) PRIMARY KEY,
    owner_user_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(190) NOT NULL,
    code VARCHAR(32) NOT NULL UNIQUE,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_referral_campaigns_owner (owner_user_id),
    CONSTRAINT fk_referral_campaigns_owner FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS referral_attributions (
    user_id BIGINT UNSIGNED PRIMARY KEY,
    campaign_id CHAR(36) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_referral_attributions_campaign (campaign_id),
    CONSTRAINT fk_referral_attributions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_referral_attributions_campaign FOREIGN KEY (campaign_id) REFERENCES referral_campaigns(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS referral_profiles (
    user_id BIGINT UNSIGNED PRIMARY KEY,
    commission_percent DECIMAL(5,2) NOT NULL DEFAULT 10,
    balance_rub DECIMAL(14,2) NOT NULL DEFAULT 0,
    referral_code VARCHAR(32) NOT NULL UNIQUE,
    is_enabled TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_referral_profiles_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS plan_targets (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    plan_id BIGINT UNSIGNED NOT NULL,
    node_id BIGINT UNSIGNED NOT NULL,
    inbound_ids JSON NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_plan_target_node (plan_id, node_id),
    CONSTRAINT fk_plan_targets_plan FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE CASCADE,
    CONSTRAINT fk_plan_targets_node FOREIGN KEY (node_id) REFERENCES vpn_nodes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS orders (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    public_id CHAR(36) NOT NULL UNIQUE,
    user_id BIGINT UNSIGNED NOT NULL,
    plan_id BIGINT UNSIGNED NOT NULL,
    provider ENUM('cryptopay', 'yookassa') NOT NULL,
    amount DECIMAL(20,8) NOT NULL,
    currency VARCHAR(16) NOT NULL,
    status ENUM('creating', 'pending', 'paid', 'canceled', 'failed', 'refunded') NOT NULL DEFAULT 'creating',
    external_id VARCHAR(190) NULL,
    payment_url TEXT NULL,
    idempotency_key CHAR(36) NOT NULL,
    correlation_id VARCHAR(64) NULL,
    provider_payload JSON NULL,
    error_message TEXT NULL,
    paid_at DATETIME NULL,
    expires_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_orders_provider_external (provider, external_id),
    INDEX idx_orders_user_created (user_id, created_at),
    INDEX idx_orders_status_expires (status, expires_at),
    INDEX idx_orders_correlation (correlation_id),
    CONSTRAINT fk_orders_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_orders_plan FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_plan_periods (
    order_id BIGINT UNSIGNED PRIMARY KEY,
    period_key CHAR(36) NULL,
    duration_days INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_order_plan_periods_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    CONSTRAINT fk_order_plan_periods_period FOREIGN KEY (period_key) REFERENCES plan_periods(period_key) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS referral_commissions (
    order_id BIGINT UNSIGNED PRIMARY KEY,
    campaign_id CHAR(36) NOT NULL,
    partner_user_id BIGINT UNSIGNED NOT NULL,
    referred_user_id BIGINT UNSIGNED NOT NULL,
    amount_rub DECIMAL(14,2) NOT NULL DEFAULT 0,
    commission_percent DECIMAL(5,2) NOT NULL DEFAULT 0,
    status VARCHAR(24) NOT NULL DEFAULT 'credited',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_referral_commissions_partner (partner_user_id, created_at),
    CONSTRAINT fk_referral_commissions_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    CONSTRAINT fk_referral_commissions_campaign FOREIGN KEY (campaign_id) REFERENCES referral_campaigns(id) ON DELETE CASCADE,
    CONSTRAINT fk_referral_commissions_partner FOREIGN KEY (partner_user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_referral_commissions_referred FOREIGN KEY (referred_user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS referral_payout_accounts (
    user_id BIGINT UNSIGNED PRIMARY KEY,
    phone VARCHAR(32) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_referral_payout_account_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS referral_withdrawals (
    id CHAR(36) PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    amount_rub DECIMAL(14,2) NOT NULL,
    phone VARCHAR(32) NOT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'pending',
    processed_by_admin_id BIGINT UNSIGNED NULL,
    requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    processed_at DATETIME NULL,
    admin_comment VARCHAR(500) NULL,
    INDEX idx_referral_withdrawals_status (status, requested_at),
    INDEX idx_referral_withdrawals_user (user_id, requested_at),
    CONSTRAINT fk_referral_withdrawal_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_referral_withdrawal_admin FOREIGN KEY (processed_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS referral_balance_transactions (
    id CHAR(36) PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    order_id BIGINT UNSIGNED NULL UNIQUE,
    withdrawal_id CHAR(36) NULL,
    transaction_type VARCHAR(32) NOT NULL,
    amount_rub DECIMAL(14,2) NOT NULL,
    note VARCHAR(500) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_referral_balance_transactions_user (user_id, created_at),
    CONSTRAINT fk_referral_balance_transaction_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_referral_balance_transaction_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE SET NULL,
    CONSTRAINT fk_referral_balance_transaction_withdrawal FOREIGN KEY (withdrawal_id) REFERENCES referral_withdrawals(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS subscriptions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    plan_id BIGINT UNSIGNED NOT NULL,
    source_order_id BIGINT UNSIGNED NOT NULL UNIQUE,
    status ENUM('provisioning', 'active', 'suspended', 'expired', 'error') NOT NULL DEFAULT 'provisioning',
    subscription_token CHAR(64) NOT NULL UNIQUE,
    device_limit SMALLINT UNSIGNED NOT NULL,
    traffic_gb INT UNSIGNED NOT NULL DEFAULT 0,
    show_keys TINYINT(1) NOT NULL DEFAULT 0,
    entitlement_version BIGINT UNSIGNED NOT NULL DEFAULT 0,
    starts_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    provisioned_at DATETIME NULL,
    last_error TEXT NULL,
    revocation_pending_at DATETIME NULL,
    ready_notified_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_subscriptions_user_status (user_id, status),
    INDEX idx_subscriptions_expiry (status, expires_at),
    CONSTRAINT fk_subscriptions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_subscriptions_plan FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE RESTRICT,
    CONSTRAINT fk_subscriptions_order FOREIGN KEY (source_order_id) REFERENCES orders(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS subscription_template_sets (
    template_key VARCHAR(64) PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    format VARCHAR(16) NOT NULL,
    active_version INT UNSIGNED NULL,
    version_counter INT UNSIGNED NOT NULL DEFAULT 0,
    revision BIGINT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    INDEX idx_subscription_template_sets_format (format, template_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS subscription_template_versions (
    id CHAR(36) PRIMARY KEY,
    template_key VARCHAR(64) NOT NULL,
    version INT UNSIGNED NOT NULL,
    config_json TEXT NOT NULL,
    created_by_admin_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_subscription_template_version (template_key, version),
    INDEX idx_subscription_template_versions_key (template_key, version),
    CONSTRAINT fk_subscription_template_version_set FOREIGN KEY (template_key) REFERENCES subscription_template_sets(template_key) ON DELETE CASCADE,
    CONSTRAINT fk_subscription_template_version_admin FOREIGN KEY (created_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS subscription_response_rules (
    id CHAR(36) PRIMARY KEY,
    rule_key VARCHAR(64) NOT NULL UNIQUE,
    name VARCHAR(120) NOT NULL,
    priority INT NOT NULL DEFAULT 100,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    match_json TEXT NOT NULL,
    action_json TEXT NOT NULL,
    revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
    created_by_admin_id BIGINT UNSIGNED NULL,
    updated_by_admin_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    INDEX idx_subscription_response_rules_eval (is_active, priority, id),
    CONSTRAINT fk_subscription_response_rule_created_admin FOREIGN KEY (created_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL,
    CONSTRAINT fk_subscription_response_rule_updated_admin FOREIGN KEY (updated_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS economic_actions (
    action_id VARCHAR(96) PRIMARY KEY,
    source_type VARCHAR(32) NOT NULL,
    source_order_id VARCHAR(190) NOT NULL,
    subscription_id BIGINT UNSIGNED NOT NULL,
    delta_type VARCHAR(32) NOT NULL,
    delta_value BIGINT NOT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'pending',
    correlation_id VARCHAR(64) NULL,
    entitlement_version BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    applied_at DATETIME NULL,
    UNIQUE KEY uq_economic_action_source (source_type, source_order_id),
    INDEX idx_economic_actions_reconcile (status, created_at),
    INDEX idx_economic_actions_subscription (subscription_id, entitlement_version),
    CONSTRAINT fk_economic_action_subscription FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE,
    CONSTRAINT chk_economic_action_source CHECK (source_type IN ('device_upgrade','traffic_addon','subscription_renewal','promo')),
    CONSTRAINT chk_economic_action_delta CHECK (delta_type IN ('device_limit','traffic_gb','expires_days')),
    CONSTRAINT chk_economic_action_value CHECK (delta_value > 0),
    CONSTRAINT chk_economic_action_status CHECK (status IN ('pending','applied'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS economic_action_outbox (
    action_id VARCHAR(96) PRIMARY KEY,
    subscription_id BIGINT UNSIGNED NOT NULL,
    entitlement_version BIGINT UNSIGNED NOT NULL,
    effect_type VARCHAR(32) NOT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'pending',
    correlation_id VARCHAR(64) NULL,
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    available_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    lock_token VARCHAR(96) NULL,
    locked_at DATETIME NULL,
    last_error TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    applied_at DATETIME NULL,
    UNIQUE KEY uq_economic_outbox_version (subscription_id, entitlement_version),
    INDEX idx_economic_outbox_pick (status, available_at, subscription_id, entitlement_version),
    INDEX idx_economic_outbox_correlation (correlation_id),
    CONSTRAINT fk_economic_outbox_action FOREIGN KEY (action_id) REFERENCES economic_actions(action_id) ON DELETE CASCADE,
    CONSTRAINT fk_economic_outbox_subscription FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE,
    CONSTRAINT chk_economic_outbox_effect CHECK (effect_type IN ('sync_entitlement')),
    CONSTRAINT chk_economic_outbox_status CHECK (status IN ('pending','processing','done'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS subscription_tombstones (
    subscription_token VARCHAR(190) PRIMARY KEY,
    plan_name VARCHAR(190) NULL,
    deleted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS subscription_names (
    subscription_id BIGINT UNSIGNED PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    display_name VARCHAR(80) NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_subscription_names_subscription FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE,
    CONSTRAINT fk_subscription_names_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS subscription_reminders (
    subscription_id BIGINT UNSIGNED NOT NULL,
    reminder_days SMALLINT UNSIGNED NOT NULL,
    expires_at DATETIME NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'processing',
    attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    telegram_message_id BIGINT NULL,
    error_message TEXT NULL,
    sent_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (subscription_id, reminder_days, expires_at),
    INDEX idx_subscription_reminders_status (status, updated_at),
    CONSTRAINT fk_subscription_reminders_subscription FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vpn_accesses (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    subscription_id BIGINT UNSIGNED NOT NULL,
    node_id BIGINT UNSIGNED NOT NULL,
    client_email VARCHAR(190) NOT NULL,
    client_uuid CHAR(36) NOT NULL,
    sub_id VARCHAR(64) NOT NULL,
    inbound_ids JSON NOT NULL,
    remote_subscription_url TEXT NULL,
    raw_links JSON NULL,
    remote_payload JSON NULL,
    status ENUM('pending', 'active', 'disabled', 'error') NOT NULL DEFAULT 'pending',
    last_error TEXT NULL,
    lease_token VARCHAR(96) NULL,
    lease_until DATETIME NULL,
    attempt INT UNSIGNED NOT NULL DEFAULT 0,
    desired_version BIGINT UNSIGNED NOT NULL DEFAULT 0,
    applied_version BIGINT UNSIGNED NOT NULL DEFAULT 0,
    desired_state VARCHAR(24) NOT NULL DEFAULT 'active',
    reconciliation_state VARCHAR(24) NOT NULL DEFAULT 'pending',
    desired_payload JSON NULL,
    desired_fingerprint CHAR(64) NULL,
    remote_idempotency_key VARCHAR(96) NULL,
    next_attempt_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_access_subscription_node (subscription_id, node_id),
    UNIQUE KEY uq_vpn_access_remote_idempotency (node_id, remote_idempotency_key),
    INDEX idx_access_client_email (client_email),
    INDEX idx_vpn_access_reconciliation (reconciliation_state, next_attempt_at, lease_until),
    CONSTRAINT fk_access_subscription FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE,
    CONSTRAINT fk_access_node FOREIGN KEY (node_id) REFERENCES vpn_nodes(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS device_registrations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    subscription_id BIGINT UNSIGNED NOT NULL,
    fingerprint_hash CHAR(64) NOT NULL,
    label VARCHAR(190) NULL,
    user_agent VARCHAR(500) NULL,
    ip_address VARCHAR(64) NULL,
    first_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_device_subscription_fingerprint (subscription_id, fingerprint_hash),
    INDEX idx_device_last_seen (last_seen_at),
    CONSTRAINT fk_device_subscription FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vpn_connection_activity (
    access_id BIGINT UNSIGNED PRIMARY KEY,
    subscription_id BIGINT UNSIGNED NOT NULL,
    node_id BIGINT UNSIGNED NOT NULL,
    client_email VARCHAR(190) NOT NULL,
    is_online TINYINT(1) NOT NULL DEFAULT 0,
    last_online_at DATETIME NULL,
    upload_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
    download_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
    active_ip_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    ip_limit_usable TINYINT(1) NULL,
    risk_level VARCHAR(16) NOT NULL DEFAULT 'none',
    risk_reason VARCHAR(500) NULL,
    synced_at DATETIME NULL,
    last_error TEXT NULL,
    INDEX idx_connection_activity_subscription (subscription_id),
    INDEX idx_connection_activity_online (is_online, last_online_at),
    CONSTRAINT fk_connection_activity_access FOREIGN KEY (access_id) REFERENCES vpn_accesses(id) ON DELETE CASCADE,
    CONSTRAINT fk_connection_activity_subscription FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE,
    CONSTRAINT fk_connection_activity_node FOREIGN KEY (node_id) REFERENCES vpn_nodes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vpn_connection_ips (
    access_id BIGINT UNSIGNED NOT NULL,
    ip_address VARCHAR(64) NOT NULL,
    first_seen_at DATETIME NOT NULL,
    last_seen_at DATETIME NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (access_id, ip_address),
    INDEX idx_connection_ips_active (is_active, last_seen_at),
    CONSTRAINT fk_connection_ips_access FOREIGN KEY (access_id) REFERENCES vpn_accesses(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tickets (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    public_id CHAR(12) NOT NULL UNIQUE,
    user_id BIGINT UNSIGNED NOT NULL,
    subject VARCHAR(190) NOT NULL,
    status ENUM('open', 'waiting_user', 'waiting_support', 'closed') NOT NULL DEFAULT 'open',
    priority ENUM('low', 'normal', 'high') NOT NULL DEFAULT 'normal',
    assignee_admin_id BIGINT UNSIGNED NULL,
    version BIGINT UNSIGNED NOT NULL DEFAULT 0,
    sla_due_at DATETIME NULL,
    first_response_at DATETIME NULL,
    forum_chat_id BIGINT NULL,
    forum_topic_id BIGINT NULL,
    forum_mapping_status VARCHAR(16) NOT NULL DEFAULT 'unmapped',
    source_catalog_order_id VARCHAR(64) NULL,
    closed_at DATETIME NULL,
    last_message_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_tickets_user_status (user_id, status),
    INDEX idx_tickets_status_last (status, last_message_at),
    INDEX idx_tickets_queue (status, priority, assignee_admin_id, sla_due_at, last_message_at),
    INDEX idx_tickets_forum_topic (forum_topic_id),
    UNIQUE KEY uq_tickets_forum_chat_topic (forum_chat_id, forum_topic_id),
    UNIQUE KEY uq_tickets_source_catalog_order (source_catalog_order_id),
    CONSTRAINT fk_tickets_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_tickets_assignee FOREIGN KEY (assignee_admin_id) REFERENCES admins(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ticket_messages (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ticket_id BIGINT UNSIGNED NOT NULL,
    sender_type ENUM('user', 'operator', 'system') NOT NULL,
    user_id BIGINT UNSIGNED NULL,
    admin_id BIGINT UNSIGNED NULL,
    body TEXT NULL,
    content_type VARCHAR(32) NOT NULL DEFAULT 'text',
    telegram_message_id BIGINT NULL,
    forum_message_id BIGINT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ticket_messages_ticket (ticket_id, id),
    CONSTRAINT fk_ticket_messages_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
    CONSTRAINT fk_ticket_messages_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_ticket_messages_admin FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ticket_message_replies (
    message_id BIGINT UNSIGNED PRIMARY KEY,
    reply_to_message_id BIGINT UNSIGNED NOT NULL,
    CONSTRAINT fk_ticket_reply_message FOREIGN KEY (message_id) REFERENCES ticket_messages(id) ON DELETE CASCADE,
    CONSTRAINT fk_ticket_reply_target FOREIGN KEY (reply_to_message_id) REFERENCES ticket_messages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ticket_read_state (
    ticket_id BIGINT UNSIGNED PRIMARY KEY,
    admin_read_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    user_read_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_ticket_read_state FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS support_rate_limits (
    scope_key VARCHAR(32) NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    window_started_at DATETIME NOT NULL,
    window_expires_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (scope_key, user_id),
    INDEX idx_support_rate_limits_expiry (window_expires_at),
    CONSTRAINT fk_support_rate_limit_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ticket_notification_outbox (
    id CHAR(36) PRIMARY KEY,
    ticket_id BIGINT UNSIGNED NOT NULL,
    message_id BIGINT UNSIGNED NULL,
    effect_key VARCHAR(190) NOT NULL UNIQUE,
    effect_type VARCHAR(40) NOT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'pending',
    correlation_id VARCHAR(64) NULL,
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    available_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    lease_token VARCHAR(96) NULL,
    lease_until DATETIME NULL,
    last_error TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at DATETIME NULL,
    INDEX idx_ticket_outbox_pick (status, available_at, lease_until, created_at),
    INDEX idx_ticket_outbox_ticket (ticket_id, id),
    INDEX idx_ticket_outbox_correlation (correlation_id),
    CONSTRAINT fk_ticket_outbox_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
    CONSTRAINT fk_ticket_outbox_message FOREIGN KEY (message_id) REFERENCES ticket_messages(id) ON DELETE CASCADE,
    CONSTRAINT chk_ticket_outbox_status CHECK (status IN ('pending','processing','done'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS reply_templates (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(64) NOT NULL UNIQUE,
    title VARCHAR(190) NOT NULL,
    body TEXT NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS instructions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    slug VARCHAR(120) NOT NULL UNIQUE,
    title VARCHAR(190) NOT NULL,
    summary VARCHAR(500) NULL,
    body TEXT NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    sort_order INT NOT NULL DEFAULT 100,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_instructions_active_sort (is_active, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_tokens (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL UNIQUE,
    auth_epoch BIGINT UNSIGNED NOT NULL DEFAULT 0,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_login_tokens_expiry (expires_at),
    CONSTRAINT fk_login_tokens_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS telegram_link_tokens (
    token_hash CHAR(64) PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    auth_epoch BIGINT UNSIGNED NOT NULL DEFAULT 0,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_telegram_link_tokens_user (user_id, expires_at),
    CONSTRAINT fk_telegram_link_tokens_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS jobs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    type VARCHAR(64) NOT NULL,
    payload JSON NOT NULL,
    dedupe_key VARCHAR(190) NULL UNIQUE,
    correlation_id VARCHAR(64) NULL,
    status ENUM('pending', 'processing', 'done', 'failed') NOT NULL DEFAULT 'pending',
    attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    available_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    locked_at DATETIME NULL,
    last_error TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_jobs_pick (status, available_at, id),
    INDEX idx_jobs_correlation (correlation_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS operational_heartbeats (
    name VARCHAR(64) PRIMARY KEY,
    status VARCHAR(24) NOT NULL,
    last_started_at DATETIME NOT NULL,
    last_succeeded_at DATETIME NULL,
    last_finished_at DATETIME NULL,
    duration_ms BIGINT UNSIGNED NULL,
    error_count INT UNSIGNED NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL,
    INDEX idx_operational_heartbeats_updated (updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS webhook_events (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    provider VARCHAR(32) NOT NULL,
    event_key VARCHAR(190) NOT NULL,
    payload JSON NULL,
    correlation_id VARCHAR(64) NULL,
    state VARCHAR(24) NOT NULL DEFAULT 'RECEIVED',
    lease_token VARCHAR(96) NULL,
    lease_until DATETIME NULL,
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    last_error TEXT NULL,
    provider_state VARCHAR(64) NULL,
    provider_revision VARCHAR(190) NULL,
    provider_payload JSON NULL,
    received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    finalized_at DATETIME NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    processed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_webhook_event (provider, event_key),
    INDEX idx_webhook_events_recovery (state, lease_until, received_at),
    INDEX idx_webhook_events_provider_revision (provider, provider_revision),
    INDEX idx_webhook_events_correlation (correlation_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS webhook_rate_limits (
    provider VARCHAR(32) NOT NULL,
    bucket_key VARCHAR(96) NOT NULL,
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    window_started_at DATETIME NOT NULL,
    window_expires_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (provider, bucket_key),
    INDEX idx_webhook_rate_limits_expiry (window_expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS telegram_inbox (
    update_id BIGINT PRIMARY KEY,
    received_at DATETIME NOT NULL,
    processing_state VARCHAR(24) NOT NULL DEFAULT 'received',
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    lease_token VARCHAR(96) NULL,
    lease_until DATETIME NULL,
    action_key VARCHAR(80) NULL,
    actor_type VARCHAR(24) NOT NULL,
    actor_id VARCHAR(32) NOT NULL,
    action_type VARCHAR(64) NOT NULL,
    target_type VARCHAR(32) NOT NULL,
    target_id VARCHAR(64) NOT NULL,
    quota_checked_at DATETIME NULL,
    last_error_code VARCHAR(120) NULL,
    processed_at DATETIME NULL,
    updated_at DATETIME NOT NULL,
    INDEX idx_telegram_inbox_recovery (processing_state, lease_until, received_at),
    INDEX idx_telegram_inbox_action (action_key, processing_state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS telegram_callback_actions (
    action_key VARCHAR(80) PRIMARY KEY,
    first_update_id BIGINT NOT NULL,
    processing_state VARCHAR(24) NOT NULL DEFAULT 'received',
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    lease_token VARCHAR(96) NULL,
    lease_until DATETIME NULL,
    quota_checked_at DATETIME NULL,
    last_error_code VARCHAR(120) NULL,
    completed_at DATETIME NULL,
    updated_at DATETIME NOT NULL,
    INDEX idx_telegram_callback_recovery (processing_state, lease_until, updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS telegram_rate_limits (
    scope_key VARCHAR(96) NOT NULL,
    bucket_key VARCHAR(96) NOT NULL,
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    window_started_at DATETIME NOT NULL,
    window_expires_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (scope_key, bucket_key),
    INDEX idx_telegram_rate_limits_expiry (window_expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_log (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    admin_id BIGINT UNSIGNED NULL,
    user_id BIGINT UNSIGNED NULL,
    action VARCHAR(120) NOT NULL,
    entity_type VARCHAR(64) NULL,
    entity_id VARCHAR(64) NULL,
    context JSON NULL,
    ip_address VARCHAR(64) NULL,
    result VARCHAR(16) NOT NULL DEFAULT 'success',
    correlation_id VARCHAR(64) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_audit_created (created_at),
    INDEX idx_audit_filters (result, action, created_at),
    INDEX idx_audit_correlation (correlation_id),
    CONSTRAINT fk_audit_admin FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE SET NULL,
    CONSTRAINT fk_audit_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS broadcasts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    admin_id BIGINT UNSIGNED NOT NULL,
    title VARCHAR(190) NOT NULL,
    message TEXT NOT NULL,
    media_type VARCHAR(16) NULL,
    media_filename VARCHAR(190) NULL,
    channel_chat_id VARCHAR(64) NULL,
    channel_status VARCHAR(16) NOT NULL DEFAULT 'none',
    channel_message_id BIGINT NULL,
    channel_error TEXT NULL,
    buttons_json JSON NULL,
    repeat_interval_hours INT UNSIGNED NOT NULL DEFAULT 0,
    repeat_until DATETIME NULL,
    repeat_count INT UNSIGNED NOT NULL DEFAULT 0,
    audience ENUM('all', 'active', 'expired') NOT NULL DEFAULT 'all',
    status ENUM('draft', 'queued', 'sending', 'sent', 'canceled', 'error') NOT NULL DEFAULT 'draft',
    total_count INT UNSIGNED NOT NULL DEFAULT 0,
    sent_count INT UNSIGNED NOT NULL DEFAULT 0,
    failed_count INT UNSIGNED NOT NULL DEFAULT 0,
    scheduled_at DATETIME NULL,
    started_at DATETIME NULL,
    finished_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_broadcast_status_schedule (status, scheduled_at),
    CONSTRAINT fk_broadcast_admin FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS broadcast_deliveries (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    broadcast_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    status ENUM('pending', 'sent', 'failed') NOT NULL DEFAULT 'pending',
    delivery_state VARCHAR(24) NOT NULL DEFAULT 'PENDING',
    attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    attempt_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    lease_token VARCHAR(96) NULL,
    lease_until DATETIME NULL,
    processing_started_at DATETIME NULL,
    telegram_message_id BIGINT NULL,
    error_message TEXT NULL,
    last_error TEXT NULL,
    sent_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_broadcast_delivery (broadcast_id, user_id),
    INDEX idx_broadcast_delivery_pick (broadcast_id, status, id),
    INDEX idx_broadcast_delivery_claim (broadcast_id, delivery_state, lease_until, id),
    CONSTRAINT fk_delivery_broadcast FOREIGN KEY (broadcast_id) REFERENCES broadcasts(id) ON DELETE CASCADE,
    CONSTRAINT fk_delivery_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS app_updates (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    admin_id BIGINT UNSIGNED NOT NULL,
    version VARCHAR(64) NOT NULL,
    previous_version VARCHAR(64) NOT NULL,
    archive_name VARCHAR(255) NOT NULL,
    archive_sha256 CHAR(64) NOT NULL,
    status ENUM('uploaded', 'validated', 'installing', 'installed', 'rolled_back', 'failed') NOT NULL,
    manifest JSON NULL,
    release_key_id VARCHAR(96) NULL,
    payload_sha256 CHAR(64) NULL,
    phase VARCHAR(190) NULL,
    recovery_state VARCHAR(32) NOT NULL DEFAULT 'none',
    recovery_artifact JSON NULL,
    backup_path TEXT NULL,
    error_message TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    installed_at DATETIME NULL,
    CONSTRAINT fk_update_admin FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS update_install_claims (
    lock_name VARCHAR(32) PRIMARY KEY,
    owner_token VARCHAR(96) NOT NULL,
    update_id BIGINT UNSIGNED NOT NULL,
    phase VARCHAR(190) NOT NULL,
    lease_until DATETIME NOT NULL,
    acquired_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    INDEX idx_update_claim_lease (lease_until)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS system_settings (
    setting_key VARCHAR(120) PRIMARY KEY,
    value_encrypted TEXT NULL,
    is_secret TINYINT(1) NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS promo_codes (
    code VARCHAR(32) PRIMARY KEY,
    plan_id BIGINT UNSIGNED NOT NULL,
    duration_days INT UNSIGNED NOT NULL,
    max_uses INT UNSIGNED NOT NULL DEFAULT 1,
    used_count INT UNSIGNED NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    expires_at DATETIME NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_promo_plan FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE RESTRICT,
    CONSTRAINT fk_promo_admin FOREIGN KEY (created_by) REFERENCES admins(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS promo_redemptions (
    promo_code VARCHAR(32) NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    order_id BIGINT UNSIGNED NULL,
    subscription_id BIGINT UNSIGNED NULL,
    economic_action_id VARCHAR(96) NULL UNIQUE,
    status VARCHAR(24) NOT NULL DEFAULT 'processing',
    error_message TEXT NULL,
    redeemed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (promo_code, user_id),
    CONSTRAINT fk_redemption_promo FOREIGN KEY (promo_code) REFERENCES promo_codes(code) ON DELETE RESTRICT,
    CONSTRAINT fk_redemption_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_redemption_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE SET NULL,
    CONSTRAINT fk_redemption_subscription FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE SET NULL,
    CONSTRAINT fk_redemption_economic_action FOREIGN KEY (economic_action_id) REFERENCES economic_actions(action_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS email_accounts (
    email VARCHAR(190) PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    verified_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_email_account_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS email_verification_codes (
    email VARCHAR(190) NOT NULL,
    purpose VARCHAR(24) NOT NULL,
    user_id BIGINT UNSIGNED NULL,
    code_hash CHAR(64) NOT NULL,
    payload TEXT NOT NULL,
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (email, purpose),
    INDEX idx_email_codes_user (user_id, purpose, expires_at),
    CONSTRAINT fk_email_codes_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS auth_rate_limits (
    action VARCHAR(48) NOT NULL,
    bucket_key VARCHAR(96) NOT NULL,
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    window_started_at DATETIME NOT NULL,
    window_expires_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (action, bucket_key),
    INDEX idx_auth_rate_limits_expiry (window_expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS auto_demo_grants (
    user_id BIGINT UNSIGNED PRIMARY KEY,
    subscription_id BIGINT UNSIGNED NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'processing',
    error_message TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_demo_grant_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_demo_grant_subscription FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS device_upgrade_orders (
    public_id CHAR(36) PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    subscription_id BIGINT UNSIGNED NOT NULL,
    provider VARCHAR(24) NOT NULL,
    quantity SMALLINT UNSIGNED NOT NULL,
    target_limit SMALLINT UNSIGNED NOT NULL,
    amount DECIMAL(20,8) NOT NULL,
    currency VARCHAR(16) NOT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'creating',
    external_id VARCHAR(190) NULL UNIQUE,
    payment_url TEXT NULL,
    idempotency_key CHAR(36) NOT NULL,
    correlation_id VARCHAR(64) NULL,
    economic_action_id VARCHAR(96) NULL UNIQUE,
    provider_payload JSON NULL,
    error_message TEXT NULL,
    paid_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_device_upgrade_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_device_upgrade_subscription FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE RESTRICT,
    CONSTRAINT fk_device_upgrade_economic_action FOREIGN KEY (economic_action_id) REFERENCES economic_actions(action_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS traffic_addon_orders (
    public_id CHAR(36) PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    subscription_id BIGINT UNSIGNED NOT NULL,
    plan_id BIGINT UNSIGNED NOT NULL,
    addon_type VARCHAR(24) NOT NULL,
    provider VARCHAR(24) NOT NULL,
    quantity SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    unit_gb INT UNSIGNED NOT NULL DEFAULT 0,
    target_traffic_gb INT UNSIGNED NULL,
    amount DECIMAL(20,8) NOT NULL,
    currency VARCHAR(16) NOT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'creating',
    external_id VARCHAR(190) NULL,
    payment_url TEXT NULL,
    idempotency_key CHAR(36) NOT NULL,
    correlation_id VARCHAR(64) NULL,
    economic_action_id VARCHAR(96) NULL,
    provider_payload JSON NULL,
    error_message TEXT NULL,
    paid_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_traffic_addon_external (provider, external_id),
    UNIQUE KEY uq_traffic_addon_economic_action (economic_action_id),
    CONSTRAINT fk_traffic_addon_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_traffic_addon_subscription FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE RESTRICT,
    CONSTRAINT fk_traffic_addon_plan FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE RESTRICT,
    CONSTRAINT fk_traffic_addon_economic_action FOREIGN KEY (economic_action_id) REFERENCES economic_actions(action_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS subscription_traffic_reset_state (
    subscription_id BIGINT UNSIGNED PRIMARY KEY,
    next_reset_at DATETIME NOT NULL,
    last_reset_at DATETIME NULL,
    last_attempt_at DATETIME NULL,
    error_message TEXT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_traffic_reset_subscription FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS subscription_renewal_orders (
    public_id CHAR(36) PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    subscription_id BIGINT UNSIGNED NULL,
    plan_id BIGINT UNSIGNED NOT NULL,
    provider VARCHAR(24) NOT NULL,
    duration_days INT UNSIGNED NOT NULL,
    amount DECIMAL(20,8) NOT NULL,
    currency VARCHAR(16) NOT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'creating',
    external_id VARCHAR(190) NULL,
    payment_url TEXT NULL,
    idempotency_key CHAR(36) NOT NULL,
    correlation_id VARCHAR(64) NULL,
    economic_action_id VARCHAR(96) NULL,
    target_expires_at DATETIME NULL,
    provider_payload JSON NULL,
    error_message TEXT NULL,
    paid_at DATETIME NULL,
    expires_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_subscription_renewal_external (provider, external_id),
    UNIQUE KEY uq_subscription_renewal_economic_action (economic_action_id),
    CONSTRAINT fk_subscription_renewal_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_subscription_renewal_subscription FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE SET NULL,
    CONSTRAINT fk_subscription_renewal_plan FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE RESTRICT,
    CONSTRAINT fk_subscription_renewal_economic_action FOREIGN KEY (economic_action_id) REFERENCES economic_actions(action_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS catalog_products (
    code VARCHAR(64) PRIMARY KEY,
    name VARCHAR(190) NOT NULL,
    description TEXT NULL,
    item_type ENUM('service','product') NOT NULL DEFAULT 'service',
    price_rub DECIMAL(12,2) NOT NULL DEFAULT 0,
    price_crypto DECIMAL(20,8) NOT NULL DEFAULT 0,
    crypto_asset VARCHAR(16) NOT NULL DEFAULT 'USDT',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    sort_order INT NOT NULL DEFAULT 100,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS catalog_orders (
    public_id CHAR(36) PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    product_code VARCHAR(64) NOT NULL,
    provider VARCHAR(24) NOT NULL,
    amount DECIMAL(20,8) NOT NULL,
    currency VARCHAR(16) NOT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'creating',
    external_id VARCHAR(190) NULL UNIQUE,
    payment_url TEXT NULL,
    idempotency_key CHAR(36) NOT NULL,
    correlation_id VARCHAR(64) NULL,
    provider_payload JSON NULL,
    ticket_id BIGINT UNSIGNED NULL,
    error_message TEXT NULL,
    paid_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_catalog_order_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_catalog_order_product FOREIGN KEY (product_code) REFERENCES catalog_products(code) ON DELETE RESTRICT,
    CONSTRAINT fk_catalog_order_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS backup_records (
    id CHAR(36) PRIMARY KEY,
    backup_type VARCHAR(24) NOT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'created',
    filename VARCHAR(255) NOT NULL,
    storage_path TEXT NULL,
    size_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
    sha256 CHAR(64) NOT NULL,
    telegram_chat_id VARCHAR(64) NULL,
    telegram_message_id BIGINT NULL,
    error_message TEXT NULL,
    cleanup_attempts INTEGER NOT NULL DEFAULT 0,
    cleanup_error TEXT NULL,
    created_by_admin_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    sent_at DATETIME NULL,
    INDEX idx_backup_records_created (created_at),
    CONSTRAINT fk_backup_record_admin FOREIGN KEY (created_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS legacy_imports (
    id CHAR(36) PRIMARY KEY,
    admin_id BIGINT UNSIGNED NULL,
    source_hash CHAR(64) NOT NULL UNIQUE,
    archive_name VARCHAR(255) NOT NULL,
    archive_path TEXT NULL,
    database_path TEXT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'analyzed',
    selected_plan_id BIGINT UNSIGNED NULL,
    summary_json JSON NULL,
    result_json JSON NULL,
    error_message TEXT NULL,
    import_mode VARCHAR(16) NULL,
    phase VARCHAR(24) NULL,
    checkpoint_json JSON NULL,
    parameters_json JSON NULL,
    lease_token VARCHAR(96) NULL,
    lease_until DATETIME NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    started_at DATETIME NULL,
    updated_at DATETIME NULL,
    cleanup_status VARCHAR(24) NOT NULL DEFAULT 'pending',
    cleanup_attempts INTEGER NOT NULL DEFAULT 0,
    cleanup_error TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at DATETIME NULL,
    INDEX idx_legacy_imports_created (created_at),
    INDEX idx_legacy_imports_recovery (status, lease_until, updated_at),
    CONSTRAINT fk_legacy_import_admin FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE SET NULL,
    CONSTRAINT fk_legacy_import_plan FOREIGN KEY (selected_plan_id) REFERENCES plans(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS legacy_import_users (
    import_id CHAR(36) NOT NULL,
    telegram_id BIGINT NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    plan_id BIGINT UNSIGNED NOT NULL,
    subscription_id BIGINT UNSIGNED NULL,
    outcome VARCHAR(32) NOT NULL,
    balance_imported DECIMAL(14,2) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (import_id, telegram_id),
    CONSTRAINT fk_legacy_import_user_import FOREIGN KEY (import_id) REFERENCES legacy_imports(id) ON DELETE CASCADE,
    CONSTRAINT fk_legacy_import_user_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_legacy_import_user_plan FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE RESTRICT,
    CONSTRAINT fk_legacy_import_user_subscription FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS legacy_referral_accruals (
    import_id CHAR(36) NOT NULL,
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
    INDEX idx_legacy_accrual_partner (partner_user_id, accrued_at),
    CONSTRAINT fk_legacy_accrual_import FOREIGN KEY (import_id) REFERENCES legacy_imports(id) ON DELETE CASCADE,
    CONSTRAINT fk_legacy_accrual_partner FOREIGN KEY (partner_user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_legacy_accrual_payer FOREIGN KEY (payer_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS news_media_quota_locks (
    scope_key VARCHAR(96) PRIMARY KEY,
    updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS news_media (
    filename VARCHAR(190) PRIMARY KEY,
    admin_id BIGINT UNSIGNED NULL,
    broadcast_id BIGINT UNSIGNED NULL,
    media_type VARCHAR(16) NOT NULL,
    size_bytes BIGINT UNSIGNED NOT NULL,
    status VARCHAR(24) NOT NULL,
    lease_token VARCHAR(96) NULL,
    lease_until DATETIME NULL,
    cleanup_attempts INTEGER NOT NULL DEFAULT 0,
    cleanup_error TEXT NULL,
    created_at DATETIME NOT NULL,
    attached_at DATETIME NULL,
    updated_at DATETIME NOT NULL,
    INDEX idx_news_media_quota (status, admin_id, created_at),
    INDEX idx_news_media_cleanup (status, lease_until, updated_at),
    INDEX idx_news_media_broadcast (broadcast_id),
    CONSTRAINT fk_news_media_admin FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE SET NULL,
    CONSTRAINT fk_news_media_broadcast FOREIGN KEY (broadcast_id) REFERENCES broadcasts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS product_events (
    id CHAR(36) PRIMARY KEY,
    taxonomy_version VARCHAR(16) NOT NULL,
    event_name VARCHAR(64) NOT NULL,
    idempotency_key CHAR(64) NOT NULL UNIQUE,
    user_id BIGINT UNSIGNED NOT NULL,
    subject_type VARCHAR(40) NOT NULL,
    subject_id VARCHAR(96) NOT NULL,
    origin VARCHAR(32) NOT NULL,
    context_json TEXT NULL,
    occurred_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL,
    INDEX idx_product_events_funnel (event_name,occurred_at,user_id),
    INDEX idx_product_events_subject (subject_type,subject_id,event_name),
    CONSTRAINT fk_product_event_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS activation_followups (
    id CHAR(36) PRIMARY KEY,
    idempotency_key CHAR(64) NOT NULL UNIQUE,
    user_id BIGINT UNSIGNED NOT NULL,
    subscription_id BIGINT UNSIGNED NOT NULL UNIQUE,
    order_id BIGINT UNSIGNED NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'open',
    reason VARCHAR(64) NOT NULL,
    channel VARCHAR(24) NOT NULL DEFAULT 'internal',
    is_marketing TINYINT(1) NOT NULL DEFAULT 0,
    attempt_count INTEGER NOT NULL DEFAULT 0,
    due_at DATETIME NOT NULL,
    suppressed_until DATETIME NULL,
    resolved_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    INDEX idx_activation_followups_queue (status,due_at,created_at),
    INDEX idx_activation_followups_user (user_id,status,created_at),
    CONSTRAINT fk_activation_followup_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_activation_followup_subscription FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE,
    CONSTRAINT fk_activation_followup_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS activation_followup_suppressions (
    user_id BIGINT UNSIGNED PRIMARY KEY,
    suppress_until DATETIME NOT NULL,
    reason VARCHAR(64) NOT NULL,
    updated_by_admin_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    INDEX idx_activation_suppressions_until (suppress_until),
    CONSTRAINT fk_activation_suppression_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_activation_suppression_admin FOREIGN KEY (updated_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS recurring_mandates (
    id CHAR(36) PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    provider VARCHAR(24) NOT NULL,
    provider_payment_method_ref VARCHAR(190) NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'PENDING',
    consent_version VARCHAR(64) NOT NULL,
    consented_at DATETIME NOT NULL,
    setup_idempotency_key CHAR(36) NOT NULL UNIQUE,
    provider_state VARCHAR(32) NULL,
    display_label VARCHAR(96) NULL,
    revoked_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_recurring_mandate_provider_ref (provider, provider_payment_method_ref),
    INDEX idx_recurring_mandates_user_status (user_id,status,created_at),
    CONSTRAINT fk_recurring_mandate_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS subscription_renewal_policies (
    id CHAR(36) PRIMARY KEY,
    subscription_id BIGINT UNSIGNED NOT NULL UNIQUE,
    mandate_id CHAR(36) NOT NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    next_attempt_at DATETIME NOT NULL,
    renewal_period_days INT UNSIGNED NOT NULL,
    grace_period_days INT UNSIGNED NOT NULL,
    grace_until DATETIME NOT NULL,
    amount DECIMAL(20,8) NOT NULL,
    currency VARCHAR(16) NOT NULL,
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    disabled_at DATETIME NULL,
    disabled_reason VARCHAR(64) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    INDEX idx_renewal_policies_due (enabled,next_attempt_at,subscription_id),
    INDEX idx_renewal_policies_mandate (mandate_id,enabled),
    CONSTRAINT fk_renewal_policy_subscription FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE,
    CONSTRAINT fk_renewal_policy_mandate FOREIGN KEY (mandate_id) REFERENCES recurring_mandates(id) ON DELETE RESTRICT,
    CHECK (renewal_period_days > 0),
    CHECK (amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS renewal_attempts (
    id CHAR(36) PRIMARY KEY,
    renewal_cycle_key VARCHAR(96) NOT NULL,
    policy_id CHAR(36) NOT NULL,
    mandate_id CHAR(36) NOT NULL,
    subscription_id BIGINT UNSIGNED NOT NULL,
    expected_amount DECIMAL(20,8) NOT NULL,
    currency VARCHAR(16) NOT NULL,
    provider VARCHAR(24) NOT NULL,
    provider_payment_id VARCHAR(190) NULL,
    state VARCHAR(24) NOT NULL DEFAULT 'SCHEDULED',
    attempt_number INT UNSIGNED NOT NULL,
    idempotency_key CHAR(36) NOT NULL UNIQUE,
    scheduled_at DATETIME NOT NULL,
    available_at DATETIME NOT NULL,
    lease_token VARCHAR(96) NULL,
    lease_until DATETIME NULL,
    execution_count INT UNSIGNED NOT NULL DEFAULT 0,
    provider_state VARCHAR(32) NULL,
    provider_revision VARCHAR(190) NULL,
    failure_classification VARCHAR(32) NULL,
    failure_code VARCHAR(96) NULL,
    financial_state VARCHAR(24) NOT NULL DEFAULT 'PENDING',
    correlation_id VARCHAR(64) NULL,
    finalized_at DATETIME NULL,
    succeeded_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_renewal_attempt_cycle (policy_id, renewal_cycle_key, attempt_number),
    UNIQUE KEY uq_renewal_attempt_provider_payment (provider, provider_payment_id),
    INDEX idx_renewal_attempts_pick (state,available_at,lease_until,created_at),
    INDEX idx_renewal_attempts_cycle (policy_id,renewal_cycle_key,attempt_number),
    INDEX idx_renewal_attempts_subscription (subscription_id,created_at),
    INDEX idx_renewal_attempts_correlation (correlation_id),
    CONSTRAINT fk_renewal_attempt_policy FOREIGN KEY (policy_id) REFERENCES subscription_renewal_policies(id) ON DELETE CASCADE,
    CONSTRAINT fk_renewal_attempt_mandate FOREIGN KEY (mandate_id) REFERENCES recurring_mandates(id) ON DELETE RESTRICT,
    CONSTRAINT fk_renewal_attempt_subscription FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE,
    CHECK (expected_amount > 0),
    CHECK (attempt_number > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS renewal_notification_outbox (
    id CHAR(36) PRIMARY KEY,
    attempt_id CHAR(36) NULL,
    policy_id CHAR(36) NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    effect_key VARCHAR(190) NOT NULL UNIQUE,
    notification_type VARCHAR(32) NOT NULL,
    message_text TEXT NOT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'pending',
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    available_at DATETIME NOT NULL,
    lease_token VARCHAR(96) NULL,
    lease_until DATETIME NULL,
    last_error TEXT NULL,
    telegram_message_id BIGINT NULL,
    created_at DATETIME NOT NULL,
    completed_at DATETIME NULL,
    INDEX idx_renewal_notifications_pick (status,available_at,created_at),
    CONSTRAINT fk_renewal_notification_attempt FOREIGN KEY (attempt_id) REFERENCES renewal_attempts(id) ON DELETE SET NULL,
    CONSTRAINT fk_renewal_notification_policy FOREIGN KEY (policy_id) REFERENCES subscription_renewal_policies(id) ON DELETE CASCADE,
    CONSTRAINT fk_renewal_notification_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS recurring_financial_events (
    id CHAR(36) PRIMARY KEY,
    attempt_id CHAR(36) NOT NULL,
    provider VARCHAR(24) NOT NULL,
    provider_event_id VARCHAR(190) NOT NULL,
    event_type VARCHAR(24) NOT NULL,
    amount DECIMAL(20,8) NOT NULL,
    currency VARCHAR(16) NOT NULL,
    occurred_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_recurring_financial_provider_event (provider, provider_event_id),
    INDEX idx_recurring_financial_attempt (attempt_id,occurred_at),
    CONSTRAINT fk_recurring_financial_attempt FOREIGN KEY (attempt_id) REFERENCES renewal_attempts(id) ON DELETE CASCADE,
    CHECK (amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
