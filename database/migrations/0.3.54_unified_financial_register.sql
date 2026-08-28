-- T14: separate finance permission for the unified read-only register/export.
--
-- Existing operators with the old payments section retain compatible access
-- after deployment, but finance is a distinct grant and can be revoked without
-- removing access to the legacy orders page. Zero-grant operators remain
-- denied. The statement is repeat-safe on SQLite and MySQL/MariaDB.
--
-- Forward recovery: keep the additive grant, redeploy the T14 route/policy and
-- rerun this migration. Deleting copied grants during rollback could revoke an
-- operator unexpectedly, so destructive rollback is intentionally omitted.

INSERT INTO admin_permissions (admin_id,section_key,created_at)
SELECT permission_source.admin_id,'finance',CURRENT_TIMESTAMP
FROM admin_permissions permission_source
WHERE permission_source.section_key='payments'
  AND NOT EXISTS (
      SELECT 1 FROM admin_permissions finance_target
      WHERE finance_target.admin_id=permission_source.admin_id AND finance_target.section_key='finance'
  );
