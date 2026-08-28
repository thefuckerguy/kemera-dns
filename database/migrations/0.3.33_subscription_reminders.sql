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
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (subscription_id, reminder_days, expires_at),
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE
);
