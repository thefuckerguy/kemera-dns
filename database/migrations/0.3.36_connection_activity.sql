CREATE TABLE IF NOT EXISTS vpn_connection_activity (
    access_id BIGINT UNSIGNED PRIMARY KEY,
    subscription_id BIGINT UNSIGNED NOT NULL,
    node_id BIGINT UNSIGNED NOT NULL,
    client_email VARCHAR(190) NOT NULL,
    is_online INTEGER NOT NULL DEFAULT 0,
    last_online_at DATETIME NULL,
    upload_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
    download_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
    active_ip_count INTEGER NOT NULL DEFAULT 0,
    ip_limit_usable INTEGER NULL,
    risk_level VARCHAR(16) NOT NULL DEFAULT 'none',
    risk_reason VARCHAR(500) NULL,
    synced_at DATETIME NULL,
    last_error TEXT NULL,
    FOREIGN KEY (access_id) REFERENCES vpn_accesses(id) ON DELETE CASCADE,
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE,
    FOREIGN KEY (node_id) REFERENCES vpn_nodes(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS vpn_connection_ips (
    access_id BIGINT UNSIGNED NOT NULL,
    ip_address VARCHAR(64) NOT NULL,
    first_seen_at DATETIME NOT NULL,
    last_seen_at DATETIME NOT NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    PRIMARY KEY (access_id, ip_address),
    FOREIGN KEY (access_id) REFERENCES vpn_accesses(id) ON DELETE CASCADE
);
