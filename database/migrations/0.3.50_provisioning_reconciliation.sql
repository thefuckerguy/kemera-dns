-- T10 durable per-access provisioning and revocation reconciliation.
--
-- The migration is additive so the previous application version can continue
-- reading subscriptions and vpn_accesses during a forward recovery. Existing
-- active/disabled accesses are marked as already applied; incomplete accesses
-- and every non-disabled access of an expired subscription become durable work
-- for the reconciliation worker. Existing active subscriptions are backfilled
-- as already notified to avoid sending an old "access ready" message after the
-- update.
--
-- Forward recovery after a partial deployment is to keep these columns, deploy
-- the T10 code again and run bin/cron.php until revocation_pending_at and the
-- vpn_accesses desired/applied version gap reach zero. Destructive rollback is
-- intentionally avoided because it would discard pending remote revoke work.

ALTER TABLE subscriptions ADD COLUMN revocation_pending_at DATETIME NULL;
ALTER TABLE subscriptions ADD COLUMN ready_notified_at DATETIME NULL;

UPDATE subscriptions
SET ready_notified_at=COALESCE(provisioned_at,created_at,CURRENT_TIMESTAMP)
WHERE status='active'
  AND ready_notified_at IS NULL;

ALTER TABLE vpn_accesses ADD COLUMN lease_token VARCHAR(96) NULL;
ALTER TABLE vpn_accesses ADD COLUMN lease_until DATETIME NULL;
ALTER TABLE vpn_accesses ADD COLUMN attempt INTEGER NOT NULL DEFAULT 0;
ALTER TABLE vpn_accesses ADD COLUMN desired_version BIGINT NOT NULL DEFAULT 0;
ALTER TABLE vpn_accesses ADD COLUMN applied_version BIGINT NOT NULL DEFAULT 0;
ALTER TABLE vpn_accesses ADD COLUMN desired_state VARCHAR(24) NOT NULL DEFAULT 'active';
ALTER TABLE vpn_accesses ADD COLUMN reconciliation_state VARCHAR(24) NOT NULL DEFAULT 'pending';
ALTER TABLE vpn_accesses ADD COLUMN desired_payload JSON NULL;
ALTER TABLE vpn_accesses ADD COLUMN desired_fingerprint CHAR(64) NULL;
ALTER TABLE vpn_accesses ADD COLUMN remote_idempotency_key VARCHAR(96) NULL;
ALTER TABLE vpn_accesses ADD COLUMN next_attempt_at DATETIME NULL;

UPDATE vpn_accesses
SET remote_idempotency_key=client_uuid,
    desired_version=CASE WHEN desired_version < 1 THEN 1 ELSE desired_version END,
    applied_version=CASE
        WHEN status IN ('active','disabled') AND applied_version < 1 THEN 1
        ELSE applied_version
    END,
    desired_state=CASE WHEN status='disabled' THEN 'revoked' ELSE 'active' END,
    reconciliation_state=CASE
        WHEN status='active' THEN 'active'
        WHEN status='disabled' THEN 'revoked'
        ELSE 'pending'
    END,
    next_attempt_at=COALESCE(next_attempt_at,CURRENT_TIMESTAMP)
WHERE remote_idempotency_key IS NULL;

UPDATE vpn_accesses
SET desired_state='revoked',
    reconciliation_state='revocation_pending',
    desired_version=desired_version+1,
    next_attempt_at=CURRENT_TIMESTAMP
WHERE status<>'disabled'
  AND desired_state<>'revoked'
  AND EXISTS (
      SELECT 1
      FROM subscriptions s
      WHERE s.id=vpn_accesses.subscription_id
        AND (s.status='expired' OR s.expires_at<=CURRENT_TIMESTAMP)
  );

UPDATE subscriptions
SET revocation_pending_at=COALESCE(revocation_pending_at,CURRENT_TIMESTAMP)
WHERE status='expired'
  AND EXISTS (
      SELECT 1
      FROM vpn_accesses a
      WHERE a.subscription_id=subscriptions.id
        AND a.reconciliation_state='revocation_pending'
  );

CREATE UNIQUE INDEX uq_vpn_access_remote_idempotency ON vpn_accesses (node_id, remote_idempotency_key);
CREATE INDEX idx_vpn_access_reconciliation ON vpn_accesses (reconciliation_state, next_attempt_at, lease_until);
