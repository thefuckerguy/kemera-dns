CREATE TABLE IF NOT EXISTS ticket_message_replies (
    message_id BIGINT UNSIGNED PRIMARY KEY,
    reply_to_message_id BIGINT UNSIGNED NOT NULL,
    FOREIGN KEY (message_id) REFERENCES ticket_messages(id) ON DELETE CASCADE,
    FOREIGN KEY (reply_to_message_id) REFERENCES ticket_messages(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS user_vpn_settings (
    user_id BIGINT UNSIGNED PRIMARY KEY,
    vpn_flow VARCHAR(64) NOT NULL DEFAULT '',
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS admin_permissions (
    admin_id BIGINT UNSIGNED NOT NULL,
    section_key VARCHAR(32) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (admin_id, section_key),
    FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS support_faq_categories (
    code VARCHAR(32) PRIMARY KEY,
    title VARCHAR(190) NOT NULL,
    sort_order INTEGER NOT NULL DEFAULT 100,
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS support_faq_items (
    code VARCHAR(32) PRIMARY KEY,
    category_code VARCHAR(32) NOT NULL,
    question VARCHAR(255) NOT NULL,
    answer TEXT NOT NULL,
    sort_order INTEGER NOT NULL DEFAULT 100,
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (category_code) REFERENCES support_faq_categories(code) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS bot_menu_buttons (
    id VARCHAR(36) PRIMARY KEY,
    menu_type VARCHAR(16) NOT NULL,
    `row_number` INTEGER NOT NULL DEFAULT 1,
    `column_number` INTEGER NOT NULL DEFAULT 1,
    label VARCHAR(64) NOT NULL,
    emoji VARCHAR(16) NULL,
    custom_emoji_id VARCHAR(64) NULL,
    button_style VARCHAR(16) NOT NULL DEFAULT 'default',
    action_type VARCHAR(16) NOT NULL DEFAULT 'callback',
    action_value VARCHAR(700) NOT NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS ticket_read_state (
    ticket_id BIGINT UNSIGNED PRIMARY KEY,
    admin_read_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    user_read_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS promo_codes (
    code VARCHAR(32) PRIMARY KEY,
    plan_id BIGINT UNSIGNED NOT NULL,
    duration_days INTEGER NOT NULL,
    max_uses INTEGER NOT NULL DEFAULT 1,
    used_count INTEGER NOT NULL DEFAULT 0,
    is_active INTEGER NOT NULL DEFAULT 1,
    expires_at DATETIME NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE RESTRICT,
    FOREIGN KEY (created_by) REFERENCES admins(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS promo_redemptions (
    promo_code VARCHAR(32) NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    order_id BIGINT UNSIGNED NULL,
    subscription_id BIGINT UNSIGNED NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'processing',
    error_message TEXT NULL,
    redeemed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (promo_code, user_id),
    FOREIGN KEY (promo_code) REFERENCES promo_codes(code) ON DELETE RESTRICT,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE SET NULL,
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS email_accounts (
    email VARCHAR(190) PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    verified_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS email_verification_codes (
    email VARCHAR(190) NOT NULL,
    purpose VARCHAR(24) NOT NULL,
    code_hash VARCHAR(64) NOT NULL,
    payload TEXT NOT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (email, purpose)
);

CREATE TABLE IF NOT EXISTS auto_demo_grants (
    user_id BIGINT UNSIGNED PRIMARY KEY,
    subscription_id BIGINT UNSIGNED NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'processing',
    error_message TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS device_upgrade_orders (
    public_id VARCHAR(36) PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    subscription_id BIGINT UNSIGNED NOT NULL,
    provider VARCHAR(24) NOT NULL,
    quantity INTEGER NOT NULL,
    target_limit INTEGER NOT NULL,
    amount DECIMAL(20,8) NOT NULL,
    currency VARCHAR(16) NOT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'creating',
    external_id VARCHAR(190) NULL UNIQUE,
    payment_url TEXT NULL,
    idempotency_key VARCHAR(36) NOT NULL,
    provider_payload TEXT NULL,
    error_message TEXT NULL,
    paid_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS catalog_products (
    code VARCHAR(64) PRIMARY KEY,
    name VARCHAR(190) NOT NULL,
    description TEXT NULL,
    item_type VARCHAR(24) NOT NULL DEFAULT 'service',
    price_rub DECIMAL(12,2) NOT NULL DEFAULT 0,
    price_crypto DECIMAL(20,8) NOT NULL DEFAULT 0,
    crypto_asset VARCHAR(16) NOT NULL DEFAULT 'USDT',
    is_active INTEGER NOT NULL DEFAULT 1,
    sort_order INTEGER NOT NULL DEFAULT 100,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS catalog_orders (
    public_id VARCHAR(36) PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    product_code VARCHAR(64) NOT NULL,
    provider VARCHAR(24) NOT NULL,
    amount DECIMAL(20,8) NOT NULL,
    currency VARCHAR(16) NOT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'creating',
    external_id VARCHAR(190) NULL UNIQUE,
    payment_url TEXT NULL,
    idempotency_key VARCHAR(36) NOT NULL,
    provider_payload TEXT NULL,
    ticket_id BIGINT UNSIGNED NULL,
    error_message TEXT NULL,
    paid_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (product_code) REFERENCES catalog_products(code) ON DELETE RESTRICT,
    FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE SET NULL
);
