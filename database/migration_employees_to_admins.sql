-- PRIMIS: employee records (Settings > Employees) belong to the administrators, not HRO.
--   HRO loses view/add/edit/deactivate employees.
--   System Administrator and Super Administrator hold all four.
-- Every change is written to the audit log. Safe to run again.

START TRANSACTION;
SET @hro   := (SELECT id FROM roles WHERE role = 'HRO');
SET @sa    := (SELECT id FROM roles WHERE role = 'System Administrator');
SET @super := (SELECT id FROM roles WHERE role = 'Super Administrator');

UPDATE role_permissions rp JOIN permissions p ON p.id = rp.permission_id
SET rp.is_active = 0
WHERE rp.role_id = @hro AND p.permission_name IN ('view_employees', 'add_employees', 'edit_employees', 'deactivate_employees');

INSERT INTO role_permissions (role_id, permission_id, is_active)
SELECT r.id, p.id, 1 FROM permissions p JOIN (SELECT @sa AS id UNION SELECT @super) r
WHERE p.is_active = 1 AND p.permission_name IN ('view_employees', 'add_employees', 'edit_employees', 'deactivate_employees')
ON DUPLICATE KEY UPDATE is_active = 1;

-- holders of the changed roles sign in again (their authorisation changed)
UPDATE users u SET u.auth_version = u.auth_version + 1
WHERE EXISTS (SELECT 1 FROM user_roles ur WHERE ur.user_id = u.id AND ur.is_active = 1 AND ur.role_id IN (@hro, @sa, @super));

INSERT INTO audit_logs (user_id, event_type, description)
SELECT NULL, 'role_permissions.updated', 'Employee records moved to administrators: HRO no longer views/adds/edits/deactivates employees; System Administrator and Super Administrator hold all four'
WHERE NOT EXISTS (SELECT 1 FROM audit_logs WHERE event_type = 'role_permissions.updated' AND description LIKE 'Employee records moved to administrators%');
COMMIT;

SELECT r.role, GROUP_CONCAT(p.permission_name ORDER BY p.permission_name) AS employee_permissions
FROM roles r JOIN role_permissions rp ON rp.role_id = r.id AND rp.is_active = 1 JOIN permissions p ON p.id = rp.permission_id
WHERE p.permission_name LIKE '%\_employees' GROUP BY r.role;
