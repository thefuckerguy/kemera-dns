-- Exact database/schema.sqlite.sql extracted from the original 0.3.42 release archive.
PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS admins (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username TEXT NOT NULL UNIQUE,
    password_hash TEXT NOT NULL,
    display_name TEXT NOT NULL,
    role TEXT NOT NULL DEFAULT 'operator',
    is_active INTEGER NOT NULL DEFAULT 1,
    last_login_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS admin_permissions (
    admin_id INTEGER NOT NULL,
    section_key TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (admin_id, section_key),
    FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE CASCADE
);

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
    email_verified_at TEXT NULL,
    tag TEXT NULL,
    language_code TEXT NULL,
    bot_state TEXT NULL,
    bot_state_data TEXT NULL,
    is_blocked INTEGER NOT NULL DEFAULT 0,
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
    subscription_url_template TEXT NULL,
    verify_tls INTEGER NOT NULL DEFAULT 1,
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
    starts_at TEXT NOT NULL,
    expires_at TEXT NOT NULL,
    provisioned_at TEXT NULL,
    last_error TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE RESTRICT,
    FOREIGN KEY (source_order_id) REFERENCES orders(id) ON DELETE RESTRICT
);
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
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(subscription_id, node_id),
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE,
    FOREIGN KEY (node_id) REFERENCES vpn_nodes(id) ON DELETE RESTRICT
);
CREATE INDEX IF NOT EXISTS idx_access_client_email ON vpn_accesses(client_email);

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
    forum_topic_id INTEGER NULL,
    closed_at TEXT NULL,
    last_message_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
);
CREATE INDEX IF NOT EXISTS idx_tickets_user_status ON tickets(user_id, status);
CREATE INDEX IF NOT EXISTS idx_tickets_status_last ON tickets(status, last_message_at);
CREATE INDEX IF NOT EXISTS idx_tickets_forum_topic ON tickets(forum_topic_id);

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
    expires_at TEXT NOT NULL,
    used_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_login_tokens_expiry ON login_tokens(expires_at);

CREATE TABLE IF NOT EXISTS telegram_link_tokens (
    token_hash TEXT PRIMARY KEY,
    user_id INTEGER NOT NULL,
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
    status TEXT NOT NULL DEFAULT 'pending',
    attempts INTEGER NOT NULL DEFAULT 0,
    available_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    locked_at TEXT NULL,
    last_error TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_jobs_pick ON jobs(status, available_at, id);

CREATE TABLE IF NOT EXISTS webhook_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    provider TEXT NOT NULL,
    event_key TEXT NOT NULL,
    payload TEXT NULL,
    processed_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(provider, event_key)
);

CREATE TABLE IF NOT EXISTS audit_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    admin_id INTEGER NULL,
    user_id INTEGER NULL,
    action TEXT NOT NULL,
    entity_type TEXT NULL,
    entity_id TEXT NULL,
    context TEXT NULL,
    ip_address TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE SET NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_audit_created ON audit_log(created_at);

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
    attempts INTEGER NOT NULL DEFAULT 0,
    telegram_message_id INTEGER NULL,
    error_message TEXT NULL,
    sent_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(broadcast_id, user_id),
    FOREIGN KEY (broadcast_id) REFERENCES broadcasts(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_broadcast_delivery_pick ON broadcast_deliveries(broadcast_id, status, id);

CREATE TABLE IF NOT EXISTS app_updates (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    admin_id INTEGER NOT NULL,
    version TEXT NOT NULL,
    previous_version TEXT NOT NULL,
    archive_name TEXT NOT NULL,
    archive_sha256 TEXT NOT NULL,
    status TEXT NOT NULL,
    manifest TEXT NULL,
    backup_path TEXT NULL,
    error_message TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    installed_at TEXT NULL,
    FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE RESTRICT
);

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
    status TEXT NOT NULL DEFAULT 'processing',
    error_message TEXT NULL,
    redeemed_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (promo_code, user_id),
    FOREIGN KEY (promo_code) REFERENCES promo_codes(code) ON DELETE RESTRICT,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE SET NULL,
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE SET NULL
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
    code_hash TEXT NOT NULL,
    payload TEXT NOT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    expires_at TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (email, purpose)
);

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
    provider_payload TEXT NULL,
    error_message TEXT NULL,
    paid_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE RESTRICT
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
    provider_payload TEXT NULL,
    error_message TEXT NULL,
    paid_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(provider, external_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE RESTRICT,
    FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE RESTRICT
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
    target_expires_at TEXT NULL,
    provider_payload TEXT NULL,
    error_message TEXT NULL,
    paid_at TEXT NULL,
    expires_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(provider, external_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE SET NULL,
    FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE RESTRICT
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
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at TEXT NULL,
    FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE SET NULL,
    FOREIGN KEY (selected_plan_id) REFERENCES plans(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_legacy_imports_created ON legacy_imports(created_at);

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
