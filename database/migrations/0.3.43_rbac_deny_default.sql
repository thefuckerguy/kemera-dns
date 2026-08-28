-- Compatibility migration for operators created before RBAC became deny-by-default.
-- Their former implicit access is materialized once as explicit grants. Removing
-- any or all grants after this migration is safe and never restores implicit access.
-- Rollback needs no reverse data migration: older code also honors these explicit
-- grants. Forward recovery is to review/remove generated grants in the staff UI.
INSERT INTO admin_permissions (admin_id, section_key)
SELECT legacy.id, sections.section_key
FROM (
    SELECT admins.id
    FROM admins
    LEFT JOIN admin_permissions existing_permission ON existing_permission.admin_id = admins.id
    WHERE admins.role = 'operator'
    GROUP BY admins.id
    HAVING COUNT(existing_permission.section_key) = 0
) legacy
CROSS JOIN (
    SELECT 'dashboard' AS section_key
    UNION ALL SELECT 'users'
    UNION ALL SELECT 'payments'
    UNION ALL SELECT 'vpn'
    UNION ALL SELECT 'support'
    UNION ALL SELECT 'content'
    UNION ALL SELECT 'marketing'
    UNION ALL SELECT 'system'
) sections;
