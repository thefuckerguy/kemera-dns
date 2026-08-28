CREATE TABLE IF NOT EXISTS referral_payout_accounts (
    user_id BIGINT UNSIGNED PRIMARY KEY,
    phone VARCHAR(32) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS referral_withdrawals (
    id VARCHAR(36) PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    amount_rub DECIMAL(14,2) NOT NULL,
    phone VARCHAR(32) NOT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'pending',
    processed_by_admin_id BIGINT UNSIGNED NULL,
    requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    processed_at DATETIME NULL,
    admin_comment VARCHAR(500) NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (processed_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS referral_balance_transactions (
    id VARCHAR(36) PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    order_id BIGINT UNSIGNED NULL UNIQUE,
    withdrawal_id VARCHAR(36) NULL,
    transaction_type VARCHAR(32) NOT NULL,
    amount_rub DECIMAL(14,2) NOT NULL,
    note VARCHAR(500) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE SET NULL,
    FOREIGN KEY (withdrawal_id) REFERENCES referral_withdrawals(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS vpn_inbound_order (
    node_id BIGINT UNSIGNED NOT NULL,
    inbound_id BIGINT NOT NULL,
    sort_order INT NOT NULL DEFAULT 100,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (node_id, inbound_id),
    FOREIGN KEY (node_id, inbound_id) REFERENCES vpn_inbounds(node_id, inbound_id) ON DELETE CASCADE
);

INSERT INTO bot_menu_buttons
    (id,menu_type,`row_number`,`column_number`,label,emoji,custom_emoji_id,button_style,action_type,action_value,is_active,created_at,updated_at)
SELECT
    '00000000-0000-4000-8000-000000000323','inline',3,2,'Реферальная программа','🤝','','success','callback','referral',1,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP
WHERE NOT EXISTS (SELECT 1 FROM bot_menu_buttons WHERE action_type='callback' AND action_value='referral');
