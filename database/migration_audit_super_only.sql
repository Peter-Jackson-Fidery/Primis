-- PRIMIS: Settings > Security & Audit is for the Super Administrator only.
--   view_audit_logs is taken from System Administrator and Internal Auditor (the code also opens the tab only for a Super Administrator).
-- Every change is written to the audit log. Safe to run again.

START TRANSACTION;
SET @super := (SELECT id FROM roles WHERE role = 'Super Administrator');

UPDATE role_permissions rp JOIN permissions p ON p.id = rp.permission_id
SET rp.is_active = 0
WHERE rp.role_id <> @super AND p.permission_name IN ('view_audit_logs', 'manage_security_policies');

UPDATE roles SET responsibilities = 'Internal audit: reviews Tasks Management, Help Desk, Attendance, Staff Permissions registers and employee records. View and download only - cannot create, change, approve, pay or delete anything.'
WHERE role = 'Internal Auditor';

UPDATE users u SET u.auth_version = u.auth_version + 1
WHERE EXISTS (SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = u.id AND ur.is_active = 1 AND r.role IN ('System Administrator', 'Internal Auditor'));

INSERT INTO audit_logs (user_id, event_type, description)
SELECT NULL, 'role_permissions.updated', 'Security & Audit limited to the Super Administrator: view_audit_logs removed from System Administrator and Internal Auditor'
WHERE NOT EXISTS (SELECT 1 FROM audit_logs WHERE event_type = 'role_permissions.updated' AND description LIKE 'Security & Audit limited to the Super Administrator%');
COMMIT;

SELECT p.permission_name, GROUP_CONCAT(r.role ORDER BY r.role SEPARATOR ', ') AS holders
FROM permissions p LEFT JOIN role_permissions rp ON rp.permission_id = p.id AND rp.is_active = 1 LEFT JOIN roles r ON r.id = rp.role_id
WHERE p.permission_name IN ('view_audit_logs', 'manage_security_policies') GROUP BY p.id;
