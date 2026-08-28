CREATE TABLE IF NOT EXISTS subscription_tombstones (
    subscription_token VARCHAR(190) PRIMARY KEY,
    plan_name VARCHAR(190) NULL,
    deleted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);
