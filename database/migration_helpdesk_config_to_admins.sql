-- PRIMIS: Help Desk configuration (Categories, Preferred Contacts) belongs to the administrators, not the Help Desk Manager.
--   Help Desk Manager/HICT loses view/add/edit/deactivate categories and contacts.
--   System Administrator and Super Administrator hold all eight.
-- Every change is written to the audit log. Safe to run again.

START TRANSACTION;
SET @hdm   := (SELECT id FROM roles WHERE role = 'Help Desk Manager/HICT');
SET @sa    := (SELECT id FROM roles WHERE role = 'System Administrator');
SET @super := (SELECT id FROM roles WHERE role = 'Super Administrator');

UPDATE role_permissions rp JOIN permissions p ON p.id = rp.permission_id
SET rp.is_active = 0
WHERE rp.role_id = @hdm AND p.permission_name IN ('view_hd_categories', 'add_hd_categories', 'edit_hd_categories', 'deactivate_hd_categories',
    'view_hd_contacts', 'add_hd_contacts', 'edit_hd_contacts', 'deactivate_hd_contacts');

INSERT INTO role_permissions (role_id, permission_id, is_active)
SELECT r.id, p.id, 1 FROM permissions p JOIN (SELECT @sa AS id UNION SELECT @super) r
WHERE p.is_active = 1 AND p.permission_name IN ('view_hd_categories', 'add_hd_categories', 'edit_hd_categories', 'deactivate_hd_categories',
    'view_hd_contacts', 'add_hd_contacts', 'edit_hd_contacts', 'deactivate_hd_contacts')
ON DUPLICATE KEY UPDATE is_active = 1;

-- holders of the changed roles sign in again (their authorisation changed)
UPDATE users u SET u.auth_version = u.auth_version + 1
WHERE EXISTS (SELECT 1 FROM user_roles ur WHERE ur.user_id = u.id AND ur.is_active = 1 AND ur.role_id IN (@hdm, @sa, @super));

INSERT INTO audit_logs (user_id, event_type, description)
SELECT NULL, 'role_permissions.updated', 'Help Desk configuration moved to administrators: Help Desk Manager/HICT no longer manages categories and preferred contacts; System Administrator and Super Administrator hold all eight permissions'
WHERE NOT EXISTS (SELECT 1 FROM audit_logs WHERE event_type = 'role_permissions.updated' AND description LIKE 'Help Desk configuration moved to administrators%');
COMMIT;

SELECT p.permission_name, GROUP_CONCAT(r.role ORDER BY r.role SEPARATOR ', ') AS holders
FROM permissions p LEFT JOIN role_permissions rp ON rp.permission_id = p.id AND rp.is_active = 1 LEFT JOIN roles r ON r.id = rp.role_id
WHERE p.permission_name LIKE '%\_hd\_%' GROUP BY p.id ORDER BY p.permission_name;
