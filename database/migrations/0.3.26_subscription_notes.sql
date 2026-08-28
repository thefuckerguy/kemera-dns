CREATE TABLE IF NOT EXISTS subscription_notes (
    id VARCHAR(36) PRIMARY KEY,
    plan_id BIGINT UNSIGNED NULL,
    title VARCHAR(160) NOT NULL,
    body TEXT NOT NULL,
    is_active TINYINT NOT NULL DEFAULT 1,
    sort_order INT NOT NULL DEFAULT 100,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE CASCADE
);

CREATE INDEX idx_subscription_notes_plan_active ON subscription_notes(plan_id, is_active, sort_order);

ALTER TABLE users ADD COLUMN email_verified_at DATETIME NULL;

UPDATE users
SET email_verified_at=(SELECT verified_at FROM email_accounts WHERE email_accounts.user_id=users.id)
WHERE EXISTS (SELECT 1 FROM email_accounts WHERE email_accounts.user_id=users.id);

CREATE TABLE IF NOT EXISTS telegram_link_tokens (
    token_hash VARCHAR(64) PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE INDEX idx_telegram_link_tokens_user ON telegram_link_tokens(user_id, expires_at);
