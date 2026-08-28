-- T08 economic action ledger and ordered entitlement outbox.
-- The migration is additive. Existing paid source rows keep a NULL
-- economic_action_id and are never replayed automatically. New code writes the
-- pointer, ledger action, local entitlement delta and source paid state in one
-- transaction. Forward recovery is to keep the schema, redeploy T08 code and run
-- bin/cron.php until the pointer-backed reconciliation inventory reaches zero.

ALTER TABLE subscriptions ADD COLUMN entitlement_version BIGINT UNSIGNED NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS economic_actions (
    action_id VARCHAR(96) PRIMARY KEY,
    source_type VARCHAR(32) NOT NULL,
    source_order_id VARCHAR(190) NOT NULL,
    subscription_id BIGINT UNSIGNED NOT NULL,
    delta_type VARCHAR(32) NOT NULL,
    delta_value BIGINT NOT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'pending',
    entitlement_version BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    applied_at DATETIME NULL,
    UNIQUE (source_type, source_order_id),
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE,
    CHECK (source_type IN ('device_upgrade','traffic_addon','subscription_renewal','promo')),
    CHECK (delta_type IN ('device_limit','traffic_gb','expires_days')),
    CHECK (delta_value > 0),
    CHECK (status IN ('pending','applied'))
);

CREATE INDEX idx_economic_actions_reconcile ON economic_actions (status, created_at);
CREATE INDEX idx_economic_actions_subscription ON economic_actions (subscription_id, entitlement_version);

CREATE TABLE IF NOT EXISTS economic_action_outbox (
    action_id VARCHAR(96) PRIMARY KEY,
    subscription_id BIGINT UNSIGNED NOT NULL,
    entitlement_version BIGINT UNSIGNED NOT NULL,
    effect_type VARCHAR(32) NOT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'pending',
    attempts INTEGER NOT NULL DEFAULT 0,
    available_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    lock_token VARCHAR(96) NULL,
    locked_at DATETIME NULL,
    last_error TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    applied_at DATETIME NULL,
    UNIQUE (subscription_id, entitlement_version),
    FOREIGN KEY (action_id) REFERENCES economic_actions(action_id) ON DELETE CASCADE,
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE,
    CHECK (effect_type IN ('sync_entitlement')),
    CHECK (status IN ('pending','processing','done'))
);

CREATE INDEX idx_economic_outbox_pick ON economic_action_outbox (status, available_at, subscription_id, entitlement_version);

ALTER TABLE device_upgrade_orders ADD COLUMN economic_action_id VARCHAR(96) NULL;
ALTER TABLE traffic_addon_orders ADD COLUMN economic_action_id VARCHAR(96) NULL;
ALTER TABLE subscription_renewal_orders ADD COLUMN economic_action_id VARCHAR(96) NULL;
ALTER TABLE promo_redemptions ADD COLUMN economic_action_id VARCHAR(96) NULL;

CREATE UNIQUE INDEX uq_device_upgrade_economic_action ON device_upgrade_orders (economic_action_id);
CREATE UNIQUE INDEX uq_traffic_addon_economic_action ON traffic_addon_orders (economic_action_id);
CREATE UNIQUE INDEX uq_subscription_renewal_economic_action ON subscription_renewal_orders (economic_action_id);
CREATE UNIQUE INDEX uq_promo_redemption_economic_action ON promo_redemptions (economic_action_id);
