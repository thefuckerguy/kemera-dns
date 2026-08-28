CREATE TABLE IF NOT EXISTS bot_access_checks (
    user_id BIGINT UNSIGNED PRIMARY KEY,
    gate_hash VARCHAR(64) NOT NULL,
    captcha_token VARCHAR(32) NULL,
    captcha_answer_hash VARCHAR(64) NULL,
    captcha_question VARCHAR(64) NULL,
    captcha_options_json TEXT NULL,
    captcha_expires_at DATETIME NULL,
    captcha_failed_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    captcha_locked_until DATETIME NULL,
    captcha_passed_at DATETIME NULL,
    subscription_passed_at DATETIME NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
