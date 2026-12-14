-- PRIMIS: Super Administrator role.
--   Super Administrator : every setting (Roles, Permission Matrix, System Configuration, security policies) and everything
--                         the System Administrator had. Protected: cannot be deactivated or renamed, its Settings
--                         permissions cannot be removed, only a Super Administrator can give or remove it.
--   System Administrator: day-to-day administration (users, employees, financial years, titles, departments, offices,
--                         work stations, viewing the audit log), but no longer Roles, Permission Matrix,
--                         System Configuration or security policies, and cannot touch administrator accounts.
-- The current System Administrator account(s) also receive the Super Administrator role, so no one is locked out.
-- Users whose permissions change are signed out once (their authorization changed). Safe to run again.

START TRANSACTION;

INSERT INTO roles (role, responsibilities, is_active)
SELECT 'Super Administrator', 'Full control of PRIMIS settings: roles, permission matrix, system configuration, security policies and administrator accounts.', 1
WHERE NOT EXISTS (SELECT 1 FROM roles WHERE role = 'Super Administrator');
SET @super := (SELECT id FROM roles WHERE role = 'Super Administrator');
SET @sysadm := (SELECT id FROM roles WHERE role = 'System Administrator');

-- 1) Super Administrator: everything the System Administrator has, plus every Settings permission.
INSERT INTO role_permissions (role_id, permission_id, is_active)
SELECT @super, rp.permission_id, 1 FROM role_permissions rp WHERE rp.role_id = @sysadm AND rp.is_active = 1
ON DUPLICATE KEY UPDATE is_active = 1;
INSERT INTO role_permissions (role_id, permission_id, is_active)
SELECT @super, p.id, 1 FROM permissions p JOIN menus m ON m.id = p.menu_id WHERE m.menu = 'Settings' AND p.is_active = 1
ON DUPLICATE KEY UPDATE is_active = 1;

-- 2) System Administrator: no longer roles, permission matrix, system configuration or security policies.
UPDATE role_permissions rp JOIN permissions p ON p.id = rp.permission_id
SET rp.is_active = 0
WHERE rp.role_id = @sysadm AND p.permission_name IN ('manage_roles', 'manage_role_permissions', 'manage_system_configuration', 'manage_security_policies');

-- 3) Whoever is System Administrator now also becomes Super Administrator (assign others in Settings > Users later).
INSERT INTO user_roles (user_id, role_id, is_active)
SELECT ur.user_id, @super, 1 FROM user_roles ur WHERE ur.role_id = @sysadm AND ur.is_active = 1
ON DUPLICATE KEY UPDATE is_active = 1;

INSERT INTO audit_logs (user_id, event_type, description)
SELECT NULL, 'role.created', 'Super Administrator role set up: full Settings control; System Administrator limited to day-to-day administration.'
WHERE NOT EXISTS (SELECT 1 FROM audit_logs WHERE event_type = 'role.created' AND description LIKE 'Super Administrator role set up%');

COMMIT;

-- Check: the Super Administrator holders, and what each admin role can do in Settings.
SELECT u.username, r.role FROM user_roles ur JOIN users u ON u.id = ur.user_id JOIN roles r ON r.id = ur.role_id
WHERE r.role IN ('Super Administrator', 'System Administrator') AND ur.is_active = 1 ORDER BY r.role, u.username;
SELECT r.role, GROUP_CONCAT(p.permission_name ORDER BY p.id SEPARATOR ', ') AS settings_permissions
FROM roles r JOIN role_permissions rp ON rp.role_id = r.id AND rp.is_active = 1 JOIN permissions p ON p.id = rp.permission_id JOIN menus m ON m.id = p.menu_id AND m.menu = 'Settings'
WHERE r.role IN ('Super Administrator', 'System Administrator') GROUP BY r.role;
