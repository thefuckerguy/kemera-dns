-- T05: separate receipt contact data from verified login identities, bind
-- sessions/capabilities to an auth epoch and persist atomic auth rate limits.
-- The migration is additive. Old code ignores the new columns/table. Existing
-- unverified users.email values are preserved as receipt_email and removed from
-- the login-identity field. Pre-update magic/link tokens are revoked because
-- their issuing session cannot carry an auth epoch. Forward recovery is to keep
-- the additive schema, deploy T05 code again and let expired limiter rows be
-- pruned by cron; no destructive rollback is required.

ALTER TABLE admins ADD COLUMN auth_epoch BIGINT NOT NULL DEFAULT 0;

ALTER TABLE users ADD COLUMN receipt_email VARCHAR(190) NULL;
ALTER TABLE users ADD COLUMN auth_epoch BIGINT NOT NULL DEFAULT 0;

UPDATE users
SET receipt_email=email
WHERE receipt_email IS NULL
  AND email IS NOT NULL;

UPDATE users
SET email=NULL
WHERE email IS NOT NULL
  AND email_verified_at IS NULL;

ALTER TABLE login_tokens ADD COLUMN auth_epoch BIGINT NOT NULL DEFAULT 0;
UPDATE login_tokens SET used_at=COALESCE(used_at,CURRENT_TIMESTAMP);

ALTER TABLE telegram_link_tokens ADD COLUMN auth_epoch BIGINT NOT NULL DEFAULT 0;
UPDATE telegram_link_tokens SET used_at=COALESCE(used_at,CURRENT_TIMESTAMP);

ALTER TABLE email_verification_codes ADD COLUMN user_id BIGINT NULL;
CREATE INDEX idx_email_codes_user ON email_verification_codes (user_id, purpose, expires_at);

CREATE TABLE IF NOT EXISTS auth_rate_limits (
    action VARCHAR(48) NOT NULL,
    bucket_key VARCHAR(96) NOT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    window_started_at DATETIME NOT NULL,
    window_expires_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (action, bucket_key)
);

CREATE INDEX idx_auth_rate_limits_expiry ON auth_rate_limits (window_expires_at);
