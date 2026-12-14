-- PRIMIS: budget setup belongs to the administrators.
--   Progress Monitoring > Budget Creation (view_budget_progress, lock_unlock_budget),
--   Configurations > Budget Ceiling (view/update_departmental_ceiling) and Budget Deadline (view/update_budget_deadline):
--   moved from AAS PC and Planning Officer to System Administrator and Super Administrator.
--   RAS no longer sees Progress Monitoring > Task Creation, Task Reporting and Budget Creation.
-- Every change is written to the audit log. Safe to run again.

START TRANSACTION;
SET @aas   := (SELECT id FROM roles WHERE role = 'AAS PC');
SET @po    := (SELECT id FROM roles WHERE role = 'Planning Officer');
SET @ras   := (SELECT id FROM roles WHERE role = 'RAS');
SET @sa    := (SELECT id FROM roles WHERE role = 'System Administrator');
SET @super := (SELECT id FROM roles WHERE role = 'Super Administrator');

UPDATE role_permissions rp JOIN permissions p ON p.id = rp.permission_id
SET rp.is_active = 0
WHERE rp.role_id IN (@aas, @po) AND p.permission_name IN ('view_budget_progress', 'lock_unlock_budget',
    'view_departmental_ceiling', 'update_departmental_ceiling', 'view_budget_deadline', 'update_budget_deadline');

INSERT INTO role_permissions (role_id, permission_id, is_active)
SELECT r.id, p.id, 1 FROM permissions p JOIN (SELECT @sa AS id UNION SELECT @super) r
WHERE p.is_active = 1 AND p.permission_name IN ('view_budget_progress', 'lock_unlock_budget',
    'view_departmental_ceiling', 'update_departmental_ceiling', 'view_budget_deadline', 'update_budget_deadline')
ON DUPLICATE KEY UPDATE is_active = 1;

UPDATE role_permissions rp JOIN permissions p ON p.id = rp.permission_id
SET rp.is_active = 0
WHERE rp.role_id = @ras AND p.permission_name IN ('view_task_creation_progress', 'view_task_reporting_progress', 'view_budget_progress', 'lock_unlock_budget');

-- holders of the changed roles sign in again (their authorisation changed)
UPDATE users u SET u.auth_version = u.auth_version + 1
WHERE EXISTS (SELECT 1 FROM user_roles ur WHERE ur.user_id = u.id AND ur.is_active = 1 AND ur.role_id IN (@aas, @po, @ras, @sa, @super));

INSERT INTO audit_logs (user_id, event_type, description)
SELECT NULL, 'role_permissions.updated', 'Budget setup moved to administrators: Budget Creation progress/lock, Budget Ceiling and Budget Deadline moved from AAS PC and Planning Officer to System Administrator and Super Administrator; RAS no longer sees Task Creation, Task Reporting and Budget Creation progress'
WHERE NOT EXISTS (SELECT 1 FROM audit_logs WHERE event_type = 'role_permissions.updated' AND description LIKE 'Budget setup moved to administrators%');
COMMIT;

SELECT p.permission_name, GROUP_CONCAT(r.role ORDER BY r.role SEPARATOR ', ') AS holders
FROM permissions p LEFT JOIN role_permissions rp ON rp.permission_id = p.id AND rp.is_active = 1 LEFT JOIN roles r ON r.id = rp.role_id
WHERE p.permission_name IN ('view_budget_progress', 'lock_unlock_budget', 'view_departmental_ceiling', 'update_departmental_ceiling', 'view_budget_deadline',
    'update_budget_deadline', 'view_task_creation_progress', 'view_task_reporting_progress') GROUP BY p.id ORDER BY p.permission_name;
