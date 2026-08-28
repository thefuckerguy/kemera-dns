PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS admins (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username TEXT NOT NULL UNIQUE,
    password_hash TEXT NOT NULL,
    display_name TEXT NOT NULL,
    telegram_id INTEGER NULL,
    role TEXT NOT NULL DEFAULT 'operator',
    is_active INTEGER NOT NULL DEFAULT 1,
    last_login_at TEXT NULL,
    auth_epoch INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_admins_telegram_id ON admins(telegram_id);

CREATE TABLE IF NOT EXISTS admin_permissions (
    admin_id INTEGER NOT NULL,
    section_key TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (admin_id, section_key),
    FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS admin_sessions (
    id TEXT PRIMARY KEY,
    admin_id INTEGER NOT NULL,
    session_id_hash TEXT NOT NULL UNIQUE,
    created_at TEXT NOT NULL,
    last_activity_at TEXT NOT NULL,
    idle_expires_at TEXT NOT NULL,
    absolute_expires_at TEXT NOT NULL,
    ip_prefix TEXT NULL,
    user_agent_label TEXT NULL,
    user_agent_hash TEXT NULL,
    revoked_at TEXT NULL,
    revoke_reason TEXT NULL,
    FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_admin_sessions_admin_activity ON admin_sessions(admin_id, revoked_at, last_activity_at);
CREATE INDEX IF NOT EXISTS idx_admin_sessions_expiry ON admin_sessions(idle_expires_at, absolute_expires_at);

CREATE TABLE IF NOT EXISTS admin_mfa_methods (
    id TEXT PRIMARY KEY,
    admin_id INTEGER NOT NULL,
    method_type TEXT NOT NULL,
    label TEXT NOT NULL,
    status TEXT NOT NULL,
    secret_ciphertext TEXT NULL,
    public_data TEXT NULL,
    credential_id_hash TEXT NULL,
    last_used_counter INTEGER NULL,
    setup_expires_at TEXT NULL,
    verified_at TEXT NULL,
    revoked_at TEXT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_admin_mfa_admin_status ON admin_mfa_methods(admin_id, method_type, status);

CREATE TABLE IF NOT EXISTS admin_recovery_codes (
    id TEXT PRIMARY KEY,
    admin_id INTEGER NOT NULL,
    batch_id TEXT NOT NULL,
    code_hash TEXT NOT NULL,
    created_at TEXT NOT NULL,
    used_at TEXT NULL,
    revoked_at TEXT NULL,
    FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_admin_recovery_active ON admin_recovery_codes(admin_id, used_at, revoked_at);

CREATE TABLE IF NOT EXISTS management_api_keys (
    id TEXT PRIMARY KEY,
    created_by_admin_id INTEGER NULL,
    name TEXT NOT NULL,
    api_version TEXT NOT NULL,
    key_prefix TEXT NOT NULL UNIQUE,
    key_hash TEXT NOT NULL UNIQUE,
    scopes_json TEXT NOT NULL,
    status TEXT NOT NULL,
    rate_limit_per_minute INTEGER NOT NULL,
    expires_at TEXT NOT NULL,
    last_used_at TEXT NULL,
    rotated_from_id TEXT NULL,
    revoked_at TEXT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (created_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL,
    FOREIGN KEY (rotated_from_id) REFERENCES management_api_keys(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_management_api_keys_lifecycle ON management_api_keys(status, expires_at);

CREATE TABLE IF NOT EXISTS management_api_idempotency (
    api_key_id TEXT NOT NULL,
    idempotency_key_hash TEXT NOT NULL,
    request_hash TEXT NOT NULL,
    state TEXT NOT NULL,
    response_status INTEGER NULL,
    response_json TEXT NULL,
    lease_until TEXT NULL,
    expires_at TEXT NOT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    PRIMARY KEY (api_key_id, idempotency_key_hash),
    FOREIGN KEY (api_key_id) REFERENCES management_api_keys(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_management_api_idempotency_expiry ON management_api_idempotency(expires_at);

CREATE TABLE IF NOT EXISTS management_api_rate_limits (
    api_key_id TEXT NOT NULL,
    window_started_at TEXT NOT NULL,
    window_expires_at TEXT NOT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    updated_at TEXT NOT NULL,
    PRIMARY KEY (api_key_id, window_started_at),
    FOREIGN KEY (api_key_id) REFERENCES management_api_keys(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_management_api_rate_expiry ON management_api_rate_limits(window_expires_at);

CREATE TABLE IF NOT EXISTS support_faq_categories (
    code TEXT PRIMARY KEY,
    title TEXT NOT NULL,
    sort_order INTEGER NOT NULL DEFAULT 100,
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS support_faq_items (
    code TEXT PRIMARY KEY,
    category_code TEXT NOT NULL,
    question TEXT NOT NULL,
    answer TEXT NOT NULL,
    sort_order INTEGER NOT NULL DEFAULT 100,
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (category_code) REFERENCES support_faq_categories(code) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_faq_category_order ON support_faq_items(category_code, sort_order);

CREATE TABLE IF NOT EXISTS bot_menu_buttons (
    id TEXT PRIMARY KEY,
    menu_type TEXT NOT NULL,
    `row_number` INTEGER NOT NULL DEFAULT 1,
    `column_number` INTEGER NOT NULL DEFAULT 1,
    label TEXT NOT NULL,
    emoji TEXT NULL,
    custom_emoji_id TEXT NULL,
    button_style TEXT NOT NULL DEFAULT 'default',
    action_type TEXT NOT NULL DEFAULT 'callback',
    action_value TEXT NOT NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_bot_menu_order ON bot_menu_buttons(menu_type, `row_number`, `column_number`);


CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    telegram_id INTEGER NOT NULL UNIQUE,
    username TEXT NULL,
    first_name TEXT NULL,
    last_name TEXT NULL,
    email TEXT NULL,
    receipt_email TEXT NULL,
    email_verified_at TEXT NULL,
    tag TEXT NULL,
    language_code TEXT NULL,
    bot_state TEXT NULL,
    bot_state_data TEXT NULL,
    is_blocked INTEGER NOT NULL DEFAULT 0,
    auth_epoch INTEGER NOT NULL DEFAULT 0,
    last_seen_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_users_email ON users(email);
CREATE INDEX IF NOT EXISTS idx_users_last_seen ON users(last_seen_at);

CREATE TABLE IF NOT EXISTS bot_access_checks (
    user_id INTEGER PRIMARY KEY,
    gate_hash TEXT NOT NULL,
    captcha_token TEXT NULL,
    captcha_answer_hash TEXT NULL,
    captcha_question TEXT NULL,
    captcha_options_json TEXT NULL,
    captcha_expires_at TEXT NULL,
    captcha_failed_attempts INTEGER NOT NULL DEFAULT 0,
    captcha_locked_until TEXT NULL,
    captcha_passed_at TEXT NULL,
    subscription_passed_at TEXT NULL,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS plans (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    code TEXT NOT NULL UNIQUE,
    name TEXT NOT NULL,
    description TEXT NULL,
    duration_days INTEGER NOT NULL,
    price_rub NUMERIC NOT NULL DEFAULT 0,
    price_crypto NUMERIC NOT NULL DEFAULT 0,
    crypto_asset TEXT NOT NULL DEFAULT 'USDT',
    device_limit INTEGER NOT NULL DEFAULT 1,
    traffic_gb INTEGER NOT NULL DEFAULT 0,
    device_addon_enabled INTEGER NOT NULL DEFAULT 0,
    device_price_rub NUMERIC NOT NULL DEFAULT 0,
    device_price_crypto NUMERIC NOT NULL DEFAULT 0,
    traffic_addon_enabled INTEGER NOT NULL DEFAULT 0,
    traffic_package_gb INTEGER NOT NULL DEFAULT 0,
    traffic_price_rub NUMERIC NOT NULL DEFAULT 0,
    traffic_price_crypto NUMERIC NOT NULL DEFAULT 0,
    traffic_reset_enabled INTEGER NOT NULL DEFAULT 0,
    traffic_reset_price_rub NUMERIC NOT NULL DEFAULT 0,
    traffic_reset_price_crypto NUMERIC NOT NULL DEFAULT 0,
    auto_traffic_reset INTEGER NOT NULL DEFAULT 0,
    traffic_reset_interval_days INTEGER NOT NULL DEFAULT 30,
    auto_demo_enabled INTEGER NOT NULL DEFAULT 0,
    demo_duration_days INTEGER NOT NULL DEFAULT 1,
    show_keys INTEGER NOT NULL DEFAULT 0,
    is_active INTEGER NOT NULL DEFAULT 0,
    sort_order INTEGER NOT NULL DEFAULT 100,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_plans_active_sort ON plans(is_active, sort_order);

CREATE TABLE IF NOT EXISTS subscription_notes (
    id TEXT PRIMARY KEY,
    plan_id INTEGER NULL,
    title TEXT NOT NULL,
    body TEXT NOT NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    sort_order INTEGER NOT NULL DEFAULT 100,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_subscription_notes_plan_active ON subscription_notes(plan_id, is_active, sort_order);

CREATE TABLE IF NOT EXISTS plan_periods (
    period_key TEXT PRIMARY KEY,
    plan_id INTEGER NOT NULL,
    period_type TEXT NOT NULL,
    duration_days INTEGER NOT NULL,
    price_rub NUMERIC NOT NULL DEFAULT 0,
    price_crypto NUMERIC NOT NULL DEFAULT 0,
    crypto_asset TEXT NOT NULL DEFAULT 'USDT',
    is_free INTEGER NOT NULL DEFAULT 0,
    sort_order INTEGER NOT NULL DEFAULT 100,
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(plan_id, period_type, duration_days),
    FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_plan_periods_plan_type ON plan_periods(plan_id, period_type, is_active, sort_order);

CREATE TABLE IF NOT EXISTS vpn_nodes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    base_url TEXT NOT NULL,
    api_mode TEXT NOT NULL DEFAULT 'auto',
    api_token_encrypted TEXT NULL,
    username_encrypted TEXT NULL,
    password_encrypted TEXT NULL,
    credential_authority TEXT NULL,
    auth_state TEXT NOT NULL DEFAULT 'ready',
    security_revision INTEGER NOT NULL DEFAULT 0,
    subscription_url_template TEXT NULL,
    verify_tls INTEGER NOT NULL DEFAULT 1,
    tls_ca_file TEXT NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    last_check_status TEXT NULL,
    last_check_message TEXT NULL,
    last_checked_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS vpn_node_settings (
    node_id INTEGER PRIMARY KEY,
    vpn_flow TEXT NOT NULL DEFAULT '',
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (node_id) REFERENCES vpn_nodes(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS vpn_inbounds (
    node_id INTEGER NOT NULL,
    inbound_id INTEGER NOT NULL,
    source_name TEXT NOT NULL,
    display_name TEXT NULL,
    protocol TEXT NOT NULL,
    port INTEGER NOT NULL DEFAULT 0,
    is_available INTEGER NOT NULL DEFAULT 1,
    last_seen_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (node_id, inbound_id),
    FOREIGN KEY (node_id) REFERENCES vpn_nodes(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS vpn_inbound_order (
    node_id INTEGER NOT NULL,
    inbound_id INTEGER NOT NULL,
    sort_order INTEGER NOT NULL DEFAULT 100,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (node_id, inbound_id),
    FOREIGN KEY (node_id, inbound_id) REFERENCES vpn_inbounds(node_id, inbound_id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS referral_campaigns (
    id TEXT PRIMARY KEY,
    owner_user_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    code TEXT NOT NULL UNIQUE,
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_referral_campaigns_owner ON referral_campaigns(owner_user_id);

CREATE TABLE IF NOT EXISTS referral_attributions (
    user_id INTEGER PRIMARY KEY,
    campaign_id TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (campaign_id) REFERENCES referral_campaigns(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_referral_attributions_campaign ON referral_attributions(campaign_id);

CREATE TABLE IF NOT EXISTS referral_profiles (
    user_id INTEGER PRIMARY KEY,
    commission_percent NUMERIC NOT NULL DEFAULT 10,
    balance_rub NUMERIC NOT NULL DEFAULT 0,
    referral_code TEXT NOT NULL UNIQUE,
    is_enabled INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS plan_targets (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    plan_id INTEGER NOT NULL,
    node_id INTEGER NOT NULL,
    inbound_ids TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(plan_id, node_id),
    FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE CASCADE,
    FOREIGN KEY (node_id) REFERENCES vpn_nodes(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS orders (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    public_id TEXT NOT NULL UNIQUE,
    user_id INTEGER NOT NULL,
    plan_id INTEGER NOT NULL,
    provider TEXT NOT NULL,
    amount NUMERIC NOT NULL,
    currency TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'creating',
    external_id TEXT NULL,
    payment_url TEXT NULL,
    idempotency_key TEXT NOT NULL,
    correlation_id TEXT NULL,
    provider_payload TEXT NULL,
    error_message TEXT NULL,
    paid_at TEXT NULL,
    expires_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(provider, external_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE RESTRICT
);
CREATE INDEX IF NOT EXISTS idx_orders_user_created ON orders(user_id, created_at);
CREATE INDEX IF NOT EXISTS idx_orders_status_expires ON orders(status, expires_at);
CREATE INDEX IF NOT EXISTS idx_orders_correlation ON orders(correlation_id);

CREATE TABLE IF NOT EXISTS order_plan_periods (
    order_id INTEGER PRIMARY KEY,
    period_key TEXT NULL,
    duration_days INTEGER NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    FOREIGN KEY (period_key) REFERENCES plan_periods(period_key) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS referral_commissions (
    order_id INTEGER PRIMARY KEY,
    campaign_id TEXT NOT NULL,
    partner_user_id INTEGER NOT NULL,
    referred_user_id INTEGER NOT NULL,
    amount_rub NUMERIC NOT NULL DEFAULT 0,
    commission_percent NUMERIC NOT NULL DEFAULT 0,
    status TEXT NOT NULL DEFAULT 'credited',
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    FOREIGN KEY (campaign_id) REFERENCES referral_campaigns(id) ON DELETE CASCADE,
    FOREIGN KEY (partner_user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (referred_user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_referral_commissions_partner ON referral_commissions(partner_user_id, created_at);

CREATE TABLE IF NOT EXISTS referral_payout_accounts (
    user_id INTEGER PRIMARY KEY,
    phone TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS referral_withdrawals (
    id TEXT PRIMARY KEY,
    user_id INTEGER NOT NULL,
    amount_rub NUMERIC NOT NULL,
    phone TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'pending',
    processed_by_admin_id INTEGER NULL,
    requested_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    processed_at TEXT NULL,
    admin_comment TEXT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (processed_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_referral_withdrawals_status ON referral_withdrawals(status, requested_at);
CREATE INDEX IF NOT EXISTS idx_referral_withdrawals_user ON referral_withdrawals(user_id, requested_at);

CREATE TABLE IF NOT EXISTS referral_balance_transactions (
    id TEXT PRIMARY KEY,
    user_id INTEGER NOT NULL,
    order_id INTEGER NULL UNIQUE,
    withdrawal_id TEXT NULL,
    transaction_type TEXT NOT NULL,
    amount_rub NUMERIC NOT NULL,
    note TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE SET NULL,
    FOREIGN KEY (withdrawal_id) REFERENCES referral_withdrawals(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_referral_balance_transactions_user ON referral_balance_transactions(user_id, created_at);

CREATE TABLE IF NOT EXISTS subscriptions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    plan_id INTEGER NOT NULL,
    source_order_id INTEGER NOT NULL UNIQUE,
    status TEXT NOT NULL DEFAULT 'provisioning',
    subscription_token TEXT NOT NULL UNIQUE,
    device_limit INTEGER NOT NULL,
    traffic_gb INTEGER NOT NULL DEFAULT 0,
    show_keys INTEGER NOT NULL DEFAULT 0,
    entitlement_version INTEGER NOT NULL DEFAULT 0,
    starts_at TEXT NOT NULL,
    expires_at TEXT NOT NULL,
    provisioned_at TEXT NULL,
    last_error TEXT NULL,
    revocation_pending_at TEXT NULL,
    ready_notified_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE RESTRICT,
    FOREIGN KEY (source_order_id) REFERENCES orders(id) ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS subscription_template_sets (
    template_key TEXT PRIMARY KEY,
    name TEXT NOT NULL,
    format TEXT NOT NULL,
    active_version INTEGER NULL,
    version_counter INTEGER NOT NULL DEFAULT 0,
    revision INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_subscription_template_sets_format ON subscription_template_sets(format, template_key);

CREATE TABLE IF NOT EXISTS subscription_template_versions (
    id TEXT PRIMARY KEY,
    template_key TEXT NOT NULL,
    version INTEGER NOT NULL,
    config_json TEXT NOT NULL,
    created_by_admin_id INTEGER NULL,
    created_at TEXT NOT NULL,
    UNIQUE(template_key, version),
    FOREIGN KEY (template_key) REFERENCES subscription_template_sets(template_key) ON DELETE CASCADE,
    FOREIGN KEY (created_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_subscription_template_versions_key ON subscription_template_versions(template_key, version);

CREATE TABLE IF NOT EXISTS subscription_response_rules (
    id TEXT PRIMARY KEY,
    rule_key TEXT NOT NULL UNIQUE,
    name TEXT NOT NULL,
    priority INTEGER NOT NULL DEFAULT 100,
    is_active INTEGER NOT NULL DEFAULT 1,
    match_json TEXT NOT NULL,
    action_json TEXT NOT NULL,
    revision INTEGER NOT NULL DEFAULT 1,
    created_by_admin_id INTEGER NULL,
    updated_by_admin_id INTEGER NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY (created_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL,
    FOREIGN KEY (updated_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_subscription_response_rules_eval ON subscription_response_rules(is_active, priority, id);

CREATE TABLE IF NOT EXISTS economic_actions (
    action_id TEXT PRIMARY KEY,
    source_type TEXT NOT NULL,
    source_order_id TEXT NOT NULL,
    subscription_id INTEGER NOT NULL,
    delta_type TEXT NOT NULL,
    delta_value INTEGER NOT NULL,
    status TEXT NOT NULL DEFAULT 'pending',
    correlation_id TEXT NULL,
    entitlement_version INTEGER NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    applied_at TEXT NULL,
    UNIQUE(source_type, source_order_id),
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE,
    CHECK (source_type IN ('device_upgrade','traffic_addon','subscription_renewal','promo')),
    CHECK (delta_type IN ('device_limit','traffic_gb','expires_days')),
    CHECK (delta_value > 0),
    CHECK (status IN ('pending','applied'))
);
CREATE INDEX IF NOT EXISTS idx_economic_actions_reconcile ON economic_actions(status, created_at);
CREATE INDEX IF NOT EXISTS idx_economic_actions_subscription ON economic_actions(subscription_id, entitlement_version);

CREATE TABLE IF NOT EXISTS economic_action_outbox (
    action_id TEXT PRIMARY KEY,
    subscription_id INTEGER NOT NULL,
    entitlement_version INTEGER NOT NULL,
    effect_type TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'pending',
    correlation_id TEXT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    available_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    lock_token TEXT NULL,
    locked_at TEXT NULL,
    last_error TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    applied_at TEXT NULL,
    UNIQUE(subscription_id, entitlement_version),
    FOREIGN KEY (action_id) REFERENCES economic_actions(action_id) ON DELETE CASCADE,
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE,
    CHECK (effect_type IN ('sync_entitlement')),
    CHECK (status IN ('pending','processing','done'))
);
CREATE INDEX IF NOT EXISTS idx_economic_outbox_pick ON economic_action_outbox(status, available_at, subscription_id, entitlement_version);
CREATE INDEX IF NOT EXISTS idx_economic_outbox_correlation ON economic_action_outbox(correlation_id);
CREATE INDEX IF NOT EXISTS idx_subscriptions_user_status ON subscriptions(user_id, status);
CREATE INDEX IF NOT EXISTS idx_subscriptions_expiry ON subscriptions(status, expires_at);

CREATE TABLE IF NOT EXISTS subscription_tombstones (
    subscription_token TEXT PRIMARY KEY,
    plan_name TEXT NULL,
    deleted_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS subscription_names (
    subscription_id INTEGER PRIMARY KEY,
    user_id INTEGER NOT NULL,
    display_name TEXT NOT NULL,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS subscription_reminders (
    subscription_id INTEGER NOT NULL,
    reminder_days INTEGER NOT NULL,
    expires_at TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'processing',
    attempts INTEGER NOT NULL DEFAULT 0,
    telegram_message_id INTEGER NULL,
    error_message TEXT NULL,
    sent_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (subscription_id, reminder_days, expires_at),
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_subscription_reminders_status ON subscription_reminders(status, updated_at);

CREATE TABLE IF NOT EXISTS vpn_accesses (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    subscription_id INTEGER NOT NULL,
    node_id INTEGER NOT NULL,
    client_email TEXT NOT NULL,
    client_uuid TEXT NOT NULL,
    sub_id TEXT NOT NULL,
    inbound_ids TEXT NOT NULL,
    remote_subscription_url TEXT NULL,
    raw_links TEXT NULL,
    remote_payload TEXT NULL,
    status TEXT NOT NULL DEFAULT 'pending',
    last_error TEXT NULL,
    lease_token TEXT NULL,
    lease_until TEXT NULL,
    attempt INTEGER NOT NULL DEFAULT 0,
    desired_version INTEGER NOT NULL DEFAULT 0,
    applied_version INTEGER NOT NULL DEFAULT 0,
    desired_state TEXT NOT NULL DEFAULT 'active',
    reconciliation_state TEXT NOT NULL DEFAULT 'pending',
    desired_payload TEXT NULL,
    desired_fingerprint TEXT NULL,
    remote_idempotency_key TEXT NULL,
    next_attempt_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(subscription_id, node_id),
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE,
    FOREIGN KEY (node_id) REFERENCES vpn_nodes(id) ON DELETE RESTRICT
);
CREATE INDEX IF NOT EXISTS idx_access_client_email ON vpn_accesses(client_email);
CREATE UNIQUE INDEX IF NOT EXISTS uq_vpn_access_remote_idempotency ON vpn_accesses(node_id, remote_idempotency_key);
CREATE INDEX IF NOT EXISTS idx_vpn_access_reconciliation ON vpn_accesses(reconciliation_state, next_attempt_at, lease_until);

CREATE TABLE IF NOT EXISTS device_registrations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    subscription_id INTEGER NOT NULL,
    fingerprint_hash TEXT NOT NULL,
    label TEXT NULL,
    user_agent TEXT NULL,
    ip_address TEXT NULL,
    first_seen_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_seen_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(subscription_id, fingerprint_hash),
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_device_last_seen ON device_registrations(last_seen_at);

CREATE TABLE IF NOT EXISTS vpn_connection_activity (
    access_id INTEGER PRIMARY KEY,
    subscription_id INTEGER NOT NULL,
    node_id INTEGER NOT NULL,
    client_email TEXT NOT NULL,
    is_online INTEGER NOT NULL DEFAULT 0,
    last_online_at TEXT NULL,
    upload_bytes INTEGER NOT NULL DEFAULT 0,
    download_bytes INTEGER NOT NULL DEFAULT 0,
    active_ip_count INTEGER NOT NULL DEFAULT 0,
    ip_limit_usable INTEGER NULL,
    risk_level TEXT NOT NULL DEFAULT 'none',
    risk_reason TEXT NULL,
    synced_at TEXT NULL,
    last_error TEXT NULL,
    FOREIGN KEY (access_id) REFERENCES vpn_accesses(id) ON DELETE CASCADE,
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE,
    FOREIGN KEY (node_id) REFERENCES vpn_nodes(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_connection_activity_subscription ON vpn_connection_activity(subscription_id);
CREATE INDEX IF NOT EXISTS idx_connection_activity_online ON vpn_connection_activity(is_online,last_online_at);

CREATE TABLE IF NOT EXISTS vpn_connection_ips (
    access_id INTEGER NOT NULL,
    ip_address TEXT NOT NULL,
    first_seen_at TEXT NOT NULL,
    last_seen_at TEXT NOT NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    PRIMARY KEY (access_id,ip_address),
    FOREIGN KEY (access_id) REFERENCES vpn_accesses(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_connection_ips_active ON vpn_connection_ips(is_active,last_seen_at);

CREATE TABLE IF NOT EXISTS tickets (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    public_id TEXT NOT NULL UNIQUE,
    user_id INTEGER NOT NULL,
    subject TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'open',
    priority TEXT NOT NULL DEFAULT 'normal',
    assignee_admin_id INTEGER NULL,
    version INTEGER NOT NULL DEFAULT 0,
    sla_due_at TEXT NULL,
    first_response_at TEXT NULL,
    forum_chat_id INTEGER NULL,
    forum_topic_id INTEGER NULL,
    forum_mapping_status TEXT NOT NULL DEFAULT 'unmapped',
    source_catalog_order_id TEXT NULL,
    closed_at TEXT NULL,
    last_message_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (assignee_admin_id) REFERENCES admins(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_tickets_user_status ON tickets(user_id, status);
CREATE INDEX IF NOT EXISTS idx_tickets_status_last ON tickets(status, last_message_at);
CREATE INDEX IF NOT EXISTS idx_tickets_queue ON tickets(status, priority, assignee_admin_id, sla_due_at, last_message_at);
CREATE INDEX IF NOT EXISTS idx_tickets_forum_topic ON tickets(forum_topic_id);
CREATE UNIQUE INDEX IF NOT EXISTS uq_tickets_forum_chat_topic ON tickets(forum_chat_id, forum_topic_id);
CREATE UNIQUE INDEX IF NOT EXISTS uq_tickets_source_catalog_order ON tickets(source_catalog_order_id);

CREATE TABLE IF NOT EXISTS ticket_messages (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    ticket_id INTEGER NOT NULL,
    sender_type TEXT NOT NULL,
    user_id INTEGER NULL,
    admin_id INTEGER NULL,
    body TEXT NULL,
    content_type TEXT NOT NULL DEFAULT 'text',
    telegram_message_id INTEGER NULL,
    forum_message_id INTEGER NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_ticket_messages_ticket ON ticket_messages(ticket_id, id);

CREATE TABLE IF NOT EXISTS ticket_message_replies (
    message_id INTEGER PRIMARY KEY,
    reply_to_message_id INTEGER NOT NULL,
    FOREIGN KEY (message_id) REFERENCES ticket_messages(id) ON DELETE CASCADE,
    FOREIGN KEY (reply_to_message_id) REFERENCES ticket_messages(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS ticket_read_state (
    ticket_id INTEGER PRIMARY KEY,
    admin_read_message_id INTEGER NOT NULL DEFAULT 0,
    user_read_message_id INTEGER NOT NULL DEFAULT 0,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS support_rate_limits (
    scope_key TEXT NOT NULL,
    user_id INTEGER NOT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    window_started_at TEXT NOT NULL,
    window_expires_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    PRIMARY KEY (scope_key, user_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_support_rate_limits_expiry ON support_rate_limits(window_expires_at);

CREATE TABLE IF NOT EXISTS ticket_notification_outbox (
    id TEXT PRIMARY KEY,
    ticket_id INTEGER NOT NULL,
    message_id INTEGER NULL,
    effect_key TEXT NOT NULL UNIQUE,
    effect_type TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'pending',
    correlation_id TEXT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    available_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    lease_token TEXT NULL,
    lease_until TEXT NULL,
    last_error TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at TEXT NULL,
    FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
    FOREIGN KEY (message_id) REFERENCES ticket_messages(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_ticket_outbox_pick ON ticket_notification_outbox(status, available_at, lease_until, created_at);
CREATE INDEX IF NOT EXISTS idx_ticket_outbox_ticket ON ticket_notification_outbox(ticket_id, id);
CREATE INDEX IF NOT EXISTS idx_ticket_outbox_correlation ON ticket_notification_outbox(correlation_id);

CREATE TABLE IF NOT EXISTS reply_templates (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    code TEXT NOT NULL UNIQUE,
    title TEXT NOT NULL,
    body TEXT NOT NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS instructions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    slug TEXT NOT NULL UNIQUE,
    title TEXT NOT NULL,
    summary TEXT NULL,
    body TEXT NOT NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    sort_order INTEGER NOT NULL DEFAULT 100,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_instructions_active_sort ON instructions(is_active, sort_order);

CREATE TABLE IF NOT EXISTS login_tokens (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    token_hash TEXT NOT NULL UNIQUE,
    auth_epoch INTEGER NOT NULL DEFAULT 0,
    expires_at TEXT NOT NULL,
    used_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_login_tokens_expiry ON login_tokens(expires_at);

CREATE TABLE IF NOT EXISTS telegram_link_tokens (
    token_hash TEXT PRIMARY KEY,
    user_id INTEGER NOT NULL,
    auth_epoch INTEGER NOT NULL DEFAULT 0,
    expires_at TEXT NOT NULL,
    used_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_telegram_link_tokens_user ON telegram_link_tokens(user_id, expires_at);

CREATE TABLE IF NOT EXISTS jobs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    type TEXT NOT NULL,
    payload TEXT NOT NULL,
    dedupe_key TEXT NULL UNIQUE,
    correlation_id TEXT NULL,
    status TEXT NOT NULL DEFAULT 'pending',
    attempts INTEGER NOT NULL DEFAULT 0,
    available_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    locked_at TEXT NULL,
    last_error TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_jobs_pick ON jobs(status, available_at, id);
CREATE INDEX IF NOT EXISTS idx_jobs_correlation ON jobs(correlation_id);

CREATE TABLE IF NOT EXISTS operational_heartbeats (
    name TEXT PRIMARY KEY,
    status TEXT NOT NULL,
    last_started_at TEXT NOT NULL,
    last_succeeded_at TEXT NULL,
    last_finished_at TEXT NULL,
    duration_ms INTEGER NULL,
    error_count INTEGER NOT NULL DEFAULT 0,
    updated_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_operational_heartbeats_updated ON operational_heartbeats(updated_at);

CREATE TABLE IF NOT EXISTS webhook_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    provider TEXT NOT NULL,
    event_key TEXT NOT NULL,
    payload TEXT NULL,
    correlation_id TEXT NULL,
    state TEXT NOT NULL DEFAULT 'RECEIVED',
    lease_token TEXT NULL,
    lease_until TEXT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    last_error TEXT NULL,
    provider_state TEXT NULL,
    provider_revision TEXT NULL,
    provider_payload TEXT NULL,
    received_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    finalized_at TEXT NULL,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    processed_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(provider, event_key)
);
CREATE INDEX IF NOT EXISTS idx_webhook_events_recovery ON webhook_events(state, lease_until, received_at);
CREATE INDEX IF NOT EXISTS idx_webhook_events_provider_revision ON webhook_events(provider, provider_revision);
CREATE INDEX IF NOT EXISTS idx_webhook_events_correlation ON webhook_events(correlation_id);

CREATE TABLE IF NOT EXISTS webhook_rate_limits (
    provider TEXT NOT NULL,
    bucket_key TEXT NOT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    window_started_at TEXT NOT NULL,
    window_expires_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    PRIMARY KEY (provider, bucket_key)
);
CREATE INDEX IF NOT EXISTS idx_webhook_rate_limits_expiry ON webhook_rate_limits(window_expires_at);

CREATE TABLE IF NOT EXISTS telegram_inbox (
    update_id INTEGER PRIMARY KEY,
    received_at TEXT NOT NULL,
    processing_state TEXT NOT NULL DEFAULT 'received',
    attempts INTEGER NOT NULL DEFAULT 0,
    lease_token TEXT NULL,
    lease_until TEXT NULL,
    action_key TEXT NULL,
    actor_type TEXT NOT NULL,
    actor_id TEXT NOT NULL,
    action_type TEXT NOT NULL,
    target_type TEXT NOT NULL,
    target_id TEXT NOT NULL,
    quota_checked_at TEXT NULL,
    last_error_code TEXT NULL,
    processed_at TEXT NULL,
    updated_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_telegram_inbox_recovery ON telegram_inbox(processing_state, lease_until, received_at);
CREATE INDEX IF NOT EXISTS idx_telegram_inbox_action ON telegram_inbox(action_key, processing_state);

CREATE TABLE IF NOT EXISTS telegram_callback_actions (
    action_key TEXT PRIMARY KEY,
    first_update_id INTEGER NOT NULL,
    processing_state TEXT NOT NULL DEFAULT 'received',
    attempts INTEGER NOT NULL DEFAULT 0,
    lease_token TEXT NULL,
    lease_until TEXT NULL,
    quota_checked_at TEXT NULL,
    last_error_code TEXT NULL,
    completed_at TEXT NULL,
    updated_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_telegram_callback_recovery ON telegram_callback_actions(processing_state, lease_until, updated_at);

CREATE TABLE IF NOT EXISTS telegram_rate_limits (
    scope_key TEXT NOT NULL,
    bucket_key TEXT NOT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    window_started_at TEXT NOT NULL,
    window_expires_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    PRIMARY KEY (scope_key, bucket_key)
);
CREATE INDEX IF NOT EXISTS idx_telegram_rate_limits_expiry ON telegram_rate_limits(window_expires_at);

CREATE TABLE IF NOT EXISTS audit_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    admin_id INTEGER NULL,
    user_id INTEGER NULL,
    action TEXT NOT NULL,
    entity_type TEXT NULL,
    entity_id TEXT NULL,
    context TEXT NULL,
    ip_address TEXT NULL,
    result TEXT NOT NULL DEFAULT 'success',
    correlation_id TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE SET NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_audit_created ON audit_log(created_at);
CREATE INDEX IF NOT EXISTS idx_audit_filters ON audit_log(result, action, created_at);
CREATE INDEX IF NOT EXISTS idx_audit_correlation ON audit_log(correlation_id);

CREATE TABLE IF NOT EXISTS broadcasts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    admin_id INTEGER NOT NULL,
    title TEXT NOT NULL,
    message TEXT NOT NULL,
    media_type TEXT NULL,
    media_filename TEXT NULL,
    channel_chat_id TEXT NULL,
    channel_status TEXT NOT NULL DEFAULT 'none',
    channel_message_id INTEGER NULL,
    channel_error TEXT NULL,
    buttons_json TEXT NULL,
    repeat_interval_hours INTEGER NOT NULL DEFAULT 0,
    repeat_until TEXT NULL,
    repeat_count INTEGER NOT NULL DEFAULT 0,
    audience TEXT NOT NULL DEFAULT 'all',
    status TEXT NOT NULL DEFAULT 'draft',
    total_count INTEGER NOT NULL DEFAULT 0,
    sent_count INTEGER NOT NULL DEFAULT 0,
    failed_count INTEGER NOT NULL DEFAULT 0,
    scheduled_at TEXT NULL,
    started_at TEXT NULL,
    finished_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE RESTRICT
);
CREATE INDEX IF NOT EXISTS idx_broadcast_status_schedule ON broadcasts(status, scheduled_at);

CREATE TABLE IF NOT EXISTS broadcast_deliveries (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    broadcast_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    status TEXT NOT NULL DEFAULT 'pending',
    delivery_state TEXT NOT NULL DEFAULT 'PENDING',
    attempts INTEGER NOT NULL DEFAULT 0,
    attempt_count INTEGER NOT NULL DEFAULT 0,
    lease_token TEXT NULL,
    lease_until TEXT NULL,
    processing_started_at TEXT NULL,
    telegram_message_id INTEGER NULL,
    error_message TEXT NULL,
    last_error TEXT NULL,
    sent_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(broadcast_id, user_id),
    FOREIGN KEY (broadcast_id) REFERENCES broadcasts(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_broadcast_delivery_pick ON broadcast_deliveries(broadcast_id, status, id);
CREATE INDEX IF NOT EXISTS idx_broadcast_delivery_claim ON broadcast_deliveries(broadcast_id, delivery_state, lease_until, id);

CREATE TABLE IF NOT EXISTS app_updates (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    admin_id INTEGER NOT NULL,
    version TEXT NOT NULL,
    previous_version TEXT NOT NULL,
    archive_name TEXT NOT NULL,
    archive_sha256 TEXT NOT NULL,
    status TEXT NOT NULL,
    manifest TEXT NULL,
    release_key_id TEXT NULL,
    payload_sha256 TEXT NULL,
    phase TEXT NULL,
    recovery_state TEXT NOT NULL DEFAULT 'none',
    recovery_artifact TEXT NULL,
    backup_path TEXT NULL,
    error_message TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    installed_at TEXT NULL,
    FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS update_install_claims (
    lock_name TEXT PRIMARY KEY,
    owner_token TEXT NOT NULL,
    update_id INTEGER NOT NULL,
    phase TEXT NOT NULL,
    lease_until TEXT NOT NULL,
    acquired_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_update_claim_lease ON update_install_claims(lease_until);

CREATE TABLE IF NOT EXISTS system_settings (
    setting_key TEXT PRIMARY KEY,
    value_encrypted TEXT NULL,
    is_secret INTEGER NOT NULL DEFAULT 0,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS promo_codes (
    code TEXT PRIMARY KEY,
    plan_id INTEGER NOT NULL,
    duration_days INTEGER NOT NULL,
    max_uses INTEGER NOT NULL DEFAULT 1,
    used_count INTEGER NOT NULL DEFAULT 0,
    is_active INTEGER NOT NULL DEFAULT 1,
    expires_at TEXT NULL,
    created_by INTEGER NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE RESTRICT,
    FOREIGN KEY (created_by) REFERENCES admins(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS promo_redemptions (
    promo_code TEXT NOT NULL,
    user_id INTEGER NOT NULL,
    order_id INTEGER NULL,
    subscription_id INTEGER NULL,
    economic_action_id TEXT NULL UNIQUE,
    status TEXT NOT NULL DEFAULT 'processing',
    error_message TEXT NULL,
    redeemed_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (promo_code, user_id),
    FOREIGN KEY (promo_code) REFERENCES promo_codes(code) ON DELETE RESTRICT,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE SET NULL,
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE SET NULL,
    FOREIGN KEY (economic_action_id) REFERENCES economic_actions(action_id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS email_accounts (
    email TEXT PRIMARY KEY,
    user_id INTEGER NOT NULL UNIQUE,
    password_hash TEXT NOT NULL,
    verified_at TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS email_verification_codes (
    email TEXT NOT NULL,
    purpose TEXT NOT NULL,
    user_id INTEGER NULL,
    code_hash TEXT NOT NULL,
    payload TEXT NOT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    expires_at TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (email, purpose),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_email_codes_user ON email_verification_codes(user_id, purpose, expires_at);

CREATE TABLE IF NOT EXISTS auth_rate_limits (
    action TEXT NOT NULL,
    bucket_key TEXT NOT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    window_started_at TEXT NOT NULL,
    window_expires_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    PRIMARY KEY (action, bucket_key)
);
CREATE INDEX IF NOT EXISTS idx_auth_rate_limits_expiry ON auth_rate_limits(window_expires_at);

CREATE TABLE IF NOT EXISTS auto_demo_grants (
    user_id INTEGER PRIMARY KEY,
    subscription_id INTEGER NULL,
    status TEXT NOT NULL DEFAULT 'processing',
    error_message TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS device_upgrade_orders (
    public_id TEXT PRIMARY KEY,
    user_id INTEGER NOT NULL,
    subscription_id INTEGER NOT NULL,
    provider TEXT NOT NULL,
    quantity INTEGER NOT NULL,
    target_limit INTEGER NOT NULL,
    amount NUMERIC NOT NULL,
    currency TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'creating',
    external_id TEXT NULL UNIQUE,
    payment_url TEXT NULL,
    idempotency_key TEXT NOT NULL,
    correlation_id TEXT NULL,
    economic_action_id TEXT NULL UNIQUE,
    provider_payload TEXT NULL,
    error_message TEXT NULL,
    paid_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE RESTRICT,
    FOREIGN KEY (economic_action_id) REFERENCES economic_actions(action_id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS traffic_addon_orders (
    public_id TEXT PRIMARY KEY,
    user_id INTEGER NOT NULL,
    subscription_id INTEGER NOT NULL,
    plan_id INTEGER NOT NULL,
    addon_type TEXT NOT NULL,
    provider TEXT NOT NULL,
    quantity INTEGER NOT NULL DEFAULT 1,
    unit_gb INTEGER NOT NULL DEFAULT 0,
    target_traffic_gb INTEGER NULL,
    amount NUMERIC NOT NULL,
    currency TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'creating',
    external_id TEXT NULL,
    payment_url TEXT NULL,
    idempotency_key TEXT NOT NULL,
    correlation_id TEXT NULL,
    economic_action_id TEXT NULL,
    provider_payload TEXT NULL,
    error_message TEXT NULL,
    paid_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(provider, external_id),
    UNIQUE(economic_action_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE RESTRICT,
    FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE RESTRICT,
    FOREIGN KEY (economic_action_id) REFERENCES economic_actions(action_id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS subscription_traffic_reset_state (
    subscription_id INTEGER PRIMARY KEY,
    next_reset_at TEXT NOT NULL,
    last_reset_at TEXT NULL,
    last_attempt_at TEXT NULL,
    error_message TEXT NULL,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS subscription_renewal_orders (
    public_id TEXT PRIMARY KEY,
    user_id INTEGER NOT NULL,
    subscription_id INTEGER NULL,
    plan_id INTEGER NOT NULL,
    provider TEXT NOT NULL,
    duration_days INTEGER NOT NULL,
    amount NUMERIC NOT NULL,
    currency TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'creating',
    external_id TEXT NULL,
    payment_url TEXT NULL,
    idempotency_key TEXT NOT NULL,
    correlation_id TEXT NULL,
    economic_action_id TEXT NULL,
    target_expires_at TEXT NULL,
    provider_payload TEXT NULL,
    error_message TEXT NULL,
    paid_at TEXT NULL,
    expires_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(provider, external_id),
    UNIQUE(economic_action_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE SET NULL,
    FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE RESTRICT,
    FOREIGN KEY (economic_action_id) REFERENCES economic_actions(action_id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS catalog_products (
    code TEXT PRIMARY KEY,
    name TEXT NOT NULL,
    description TEXT NULL,
    item_type TEXT NOT NULL DEFAULT 'service',
    price_rub NUMERIC NOT NULL DEFAULT 0,
    price_crypto NUMERIC NOT NULL DEFAULT 0,
    crypto_asset TEXT NOT NULL DEFAULT 'USDT',
    is_active INTEGER NOT NULL DEFAULT 1,
    sort_order INTEGER NOT NULL DEFAULT 100,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS catalog_orders (
    public_id TEXT PRIMARY KEY,
    user_id INTEGER NOT NULL,
    product_code TEXT NOT NULL,
    provider TEXT NOT NULL,
    amount NUMERIC NOT NULL,
    currency TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'creating',
    external_id TEXT NULL UNIQUE,
    payment_url TEXT NULL,
    idempotency_key TEXT NOT NULL,
    correlation_id TEXT NULL,
    provider_payload TEXT NULL,
    ticket_id INTEGER NULL,
    error_message TEXT NULL,
    paid_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (product_code) REFERENCES catalog_products(code) ON DELETE RESTRICT,
    FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS backup_records (
    id TEXT PRIMARY KEY,
    backup_type TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'created',
    filename TEXT NOT NULL,
    storage_path TEXT NULL,
    size_bytes INTEGER NOT NULL DEFAULT 0,
    sha256 TEXT NOT NULL,
    telegram_chat_id TEXT NULL,
    telegram_message_id INTEGER NULL,
    error_message TEXT NULL,
    cleanup_attempts INTEGER NOT NULL DEFAULT 0,
    cleanup_error TEXT NULL,
    created_by_admin_id INTEGER NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    sent_at TEXT NULL,
    FOREIGN KEY (created_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_backup_records_created ON backup_records(created_at);

CREATE TABLE IF NOT EXISTS legacy_imports (
    id TEXT PRIMARY KEY,
    admin_id INTEGER NULL,
    source_hash TEXT NOT NULL UNIQUE,
    archive_name TEXT NOT NULL,
    archive_path TEXT NULL,
    database_path TEXT NULL,
    status TEXT NOT NULL DEFAULT 'analyzed',
    selected_plan_id INTEGER NULL,
    summary_json TEXT NULL,
    result_json TEXT NULL,
    error_message TEXT NULL,
    import_mode TEXT NULL,
    phase TEXT NULL,
    checkpoint_json TEXT NULL,
    parameters_json TEXT NULL,
    lease_token TEXT NULL,
    lease_until TEXT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    started_at TEXT NULL,
    updated_at TEXT NULL,
    cleanup_status TEXT NOT NULL DEFAULT 'pending',
    cleanup_attempts INTEGER NOT NULL DEFAULT 0,
    cleanup_error TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at TEXT NULL,
    FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE SET NULL,
    FOREIGN KEY (selected_plan_id) REFERENCES plans(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_legacy_imports_created ON legacy_imports(created_at);
CREATE INDEX IF NOT EXISTS idx_legacy_imports_recovery ON legacy_imports(status,lease_until,updated_at);

CREATE TABLE IF NOT EXISTS legacy_import_users (
    import_id TEXT NOT NULL,
    telegram_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    plan_id INTEGER NOT NULL,
    subscription_id INTEGER NULL,
    outcome TEXT NOT NULL,
    balance_imported NUMERIC NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (import_id, telegram_id),
    FOREIGN KEY (import_id) REFERENCES legacy_imports(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE RESTRICT,
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS legacy_referral_accruals (
    import_id TEXT NOT NULL,
    source_row_id INTEGER NOT NULL,
    partner_user_id INTEGER NOT NULL,
    payer_user_id INTEGER NULL,
    payer_telegram_id INTEGER NULL,
    payment_id TEXT NULL,
    amount_rub NUMERIC NOT NULL DEFAULT 0,
    commission_percent NUMERIC NOT NULL DEFAULT 0,
    bonus_rub NUMERIC NOT NULL DEFAULT 0,
    comment TEXT NULL,
    accrued_at TEXT NULL,
    PRIMARY KEY (import_id, source_row_id),
    FOREIGN KEY (import_id) REFERENCES legacy_imports(id) ON DELETE CASCADE,
    FOREIGN KEY (partner_user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (payer_user_id) REFERENCES users(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_legacy_accrual_partner ON legacy_referral_accruals(partner_user_id, accrued_at);

CREATE TABLE IF NOT EXISTS news_media_quota_locks (
    scope_key TEXT PRIMARY KEY,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS news_media (
    filename TEXT PRIMARY KEY,
    admin_id INTEGER NULL,
    broadcast_id INTEGER NULL,
    media_type TEXT NOT NULL,
    size_bytes INTEGER NOT NULL,
    status TEXT NOT NULL,
    lease_token TEXT NULL,
    lease_until TEXT NULL,
    cleanup_attempts INTEGER NOT NULL DEFAULT 0,
    cleanup_error TEXT NULL,
    created_at TEXT NOT NULL,
    attached_at TEXT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE SET NULL,
    FOREIGN KEY (broadcast_id) REFERENCES broadcasts(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_news_media_quota ON news_media(status,admin_id,created_at);
CREATE INDEX IF NOT EXISTS idx_news_media_cleanup ON news_media(status,lease_until,updated_at);
CREATE INDEX IF NOT EXISTS idx_news_media_broadcast ON news_media(broadcast_id);

CREATE TABLE IF NOT EXISTS product_events (
    id TEXT PRIMARY KEY,
    taxonomy_version TEXT NOT NULL,
    event_name TEXT NOT NULL,
    idempotency_key TEXT NOT NULL UNIQUE,
    user_id INTEGER NOT NULL,
    subject_type TEXT NOT NULL,
    subject_id TEXT NOT NULL,
    origin TEXT NOT NULL,
    context_json TEXT NULL,
    occurred_at TEXT NOT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_product_events_funnel ON product_events(event_name,occurred_at,user_id);
CREATE INDEX IF NOT EXISTS idx_product_events_subject ON product_events(subject_type,subject_id,event_name);

CREATE TABLE IF NOT EXISTS activation_followups (
    id TEXT PRIMARY KEY,
    idempotency_key TEXT NOT NULL UNIQUE,
    user_id INTEGER NOT NULL,
    subscription_id INTEGER NOT NULL UNIQUE,
    order_id INTEGER NULL,
    status TEXT NOT NULL DEFAULT 'open',
    reason TEXT NOT NULL,
    channel TEXT NOT NULL DEFAULT 'internal',
    is_marketing INTEGER NOT NULL DEFAULT 0,
    attempt_count INTEGER NOT NULL DEFAULT 0,
    due_at TEXT NOT NULL,
    suppressed_until TEXT NULL,
    resolved_at TEXT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_activation_followups_queue ON activation_followups(status,due_at,created_at);
CREATE INDEX IF NOT EXISTS idx_activation_followups_user ON activation_followups(user_id,status,created_at);

CREATE TABLE IF NOT EXISTS activation_followup_suppressions (
    user_id INTEGER PRIMARY KEY,
    suppress_until TEXT NOT NULL,
    reason TEXT NOT NULL,
    updated_by_admin_id INTEGER NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (updated_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_activation_suppressions_until ON activation_followup_suppressions(suppress_until);

CREATE TABLE IF NOT EXISTS recurring_mandates (
    id TEXT PRIMARY KEY,
    user_id INTEGER NOT NULL,
    provider TEXT NOT NULL,
    provider_payment_method_ref TEXT NULL,
    status TEXT NOT NULL DEFAULT 'PENDING',
    consent_version TEXT NOT NULL,
    consented_at TEXT NOT NULL,
    setup_idempotency_key TEXT NOT NULL UNIQUE,
    provider_state TEXT NULL,
    display_label TEXT NULL,
    revoked_at TEXT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE(provider, provider_payment_method_ref),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
);
CREATE INDEX IF NOT EXISTS idx_recurring_mandates_user_status ON recurring_mandates(user_id,status,created_at);

CREATE TABLE IF NOT EXISTS subscription_renewal_policies (
    id TEXT PRIMARY KEY,
    subscription_id INTEGER NOT NULL UNIQUE,
    mandate_id TEXT NOT NULL,
    enabled INTEGER NOT NULL DEFAULT 1,
    next_attempt_at TEXT NOT NULL,
    renewal_period_days INTEGER NOT NULL,
    grace_period_days INTEGER NOT NULL,
    grace_until TEXT NOT NULL,
    amount NUMERIC NOT NULL,
    currency TEXT NOT NULL,
    revision INTEGER NOT NULL DEFAULT 1,
    disabled_at TEXT NULL,
    disabled_reason TEXT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE,
    FOREIGN KEY (mandate_id) REFERENCES recurring_mandates(id) ON DELETE RESTRICT,
    CHECK (renewal_period_days > 0),
    CHECK (grace_period_days >= 0),
    CHECK (amount > 0)
);
CREATE INDEX IF NOT EXISTS idx_renewal_policies_due ON subscription_renewal_policies(enabled,next_attempt_at,subscription_id);
CREATE INDEX IF NOT EXISTS idx_renewal_policies_mandate ON subscription_renewal_policies(mandate_id,enabled);

CREATE TABLE IF NOT EXISTS renewal_attempts (
    id TEXT PRIMARY KEY,
    renewal_cycle_key TEXT NOT NULL,
    policy_id TEXT NOT NULL,
    mandate_id TEXT NOT NULL,
    subscription_id INTEGER NOT NULL,
    expected_amount NUMERIC NOT NULL,
    currency TEXT NOT NULL,
    provider TEXT NOT NULL,
    provider_payment_id TEXT NULL,
    state TEXT NOT NULL DEFAULT 'SCHEDULED',
    attempt_number INTEGER NOT NULL,
    idempotency_key TEXT NOT NULL UNIQUE,
    scheduled_at TEXT NOT NULL,
    available_at TEXT NOT NULL,
    lease_token TEXT NULL,
    lease_until TEXT NULL,
    execution_count INTEGER NOT NULL DEFAULT 0,
    provider_state TEXT NULL,
    provider_revision TEXT NULL,
    failure_classification TEXT NULL,
    failure_code TEXT NULL,
    financial_state TEXT NOT NULL DEFAULT 'PENDING',
    correlation_id TEXT NULL,
    finalized_at TEXT NULL,
    succeeded_at TEXT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE(policy_id, renewal_cycle_key, attempt_number),
    UNIQUE(provider, provider_payment_id),
    FOREIGN KEY (policy_id) REFERENCES subscription_renewal_policies(id) ON DELETE CASCADE,
    FOREIGN KEY (mandate_id) REFERENCES recurring_mandates(id) ON DELETE RESTRICT,
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE,
    CHECK (expected_amount > 0),
    CHECK (attempt_number > 0)
);
CREATE INDEX IF NOT EXISTS idx_renewal_attempts_pick ON renewal_attempts(state,available_at,lease_until,created_at);
CREATE INDEX IF NOT EXISTS idx_renewal_attempts_cycle ON renewal_attempts(policy_id,renewal_cycle_key,attempt_number);
CREATE INDEX IF NOT EXISTS idx_renewal_attempts_subscription ON renewal_attempts(subscription_id,created_at);
CREATE INDEX IF NOT EXISTS idx_renewal_attempts_correlation ON renewal_attempts(correlation_id);

CREATE TABLE IF NOT EXISTS renewal_notification_outbox (
    id TEXT PRIMARY KEY,
    attempt_id TEXT NULL,
    policy_id TEXT NOT NULL,
    user_id INTEGER NOT NULL,
    effect_key TEXT NOT NULL UNIQUE,
    notification_type TEXT NOT NULL,
    message_text TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'pending',
    attempts INTEGER NOT NULL DEFAULT 0,
    available_at TEXT NOT NULL,
    lease_token TEXT NULL,
    lease_until TEXT NULL,
    last_error TEXT NULL,
    telegram_message_id INTEGER NULL,
    created_at TEXT NOT NULL,
    completed_at TEXT NULL,
    FOREIGN KEY (attempt_id) REFERENCES renewal_attempts(id) ON DELETE SET NULL,
    FOREIGN KEY (policy_id) REFERENCES subscription_renewal_policies(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_renewal_notifications_pick ON renewal_notification_outbox(status,available_at,created_at);

CREATE TABLE IF NOT EXISTS recurring_financial_events (
    id TEXT PRIMARY KEY,
    attempt_id TEXT NOT NULL,
    provider TEXT NOT NULL,
    provider_event_id TEXT NOT NULL,
    event_type TEXT NOT NULL,
    amount NUMERIC NOT NULL,
    currency TEXT NOT NULL,
    occurred_at TEXT NOT NULL,
    created_at TEXT NOT NULL,
    UNIQUE(provider, provider_event_id),
    FOREIGN KEY (attempt_id) REFERENCES renewal_attempts(id) ON DELETE CASCADE,
    CHECK (amount > 0)
);
CREATE INDEX IF NOT EXISTS idx_recurring_financial_attempt ON recurring_financial_events(attempt_id,occurred_at);
