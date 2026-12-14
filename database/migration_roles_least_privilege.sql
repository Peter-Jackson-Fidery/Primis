-- PRIMIS: role redesign - least privilege, RBAC, separation of duties.
--   Every person = Normal User (personal self-service) + job role(s); a job role holds only that job's permissions.
--   1. every user holds Normal User (so removing the personal permissions from job roles takes nothing from anyone)
--   2. job roles no longer repeat Normal User's personal permissions
--   3. Budget Officer: can no longer CHANGE the Tasks Month, Cashflow Month or Cashflow (the limits on its own requests)
--   4. planning setup (Tasks Month, Cashflow Month, Cashflow, ceilings, budget deadline, budget lock) -> AAS PC and Planning Officer
--   5. System / Super Administrator: no Tasks planning setup, no Help Desk categories/contacts (Help Desk Manager has them),
--      (employee records were later moved to the administrators - migration_employees_to_admins.sql)
-- Every change is written to the audit log. Safe to run again.

START TRANSACTION;
SET @nu    := (SELECT id FROM roles WHERE role = 'Normal User');
SET @bo    := (SELECT id FROM roles WHERE role = 'Budget Officer');
SET @aas   := (SELECT id FROM roles WHERE role = 'AAS PC');
SET @po    := (SELECT id FROM roles WHERE role = 'Planning Officer');
SET @sa    := (SELECT id FROM roles WHERE role = 'System Administrator');
SET @super := (SELECT id FROM roles WHERE role = 'Super Administrator');

-- 1. Normal User for everyone who lacks it
INSERT INTO audit_logs (user_id, target_user_id, event_type, description)
SELECT NULL, u.id, 'user_role.assigned', 'Role redesign: Normal User given (every person holds Normal User for self-service)'
FROM users u WHERE NOT EXISTS (SELECT 1 FROM user_roles ur WHERE ur.user_id = u.id AND ur.role_id = @nu AND ur.is_active = 1);
INSERT INTO user_roles (user_id, role_id, is_active) SELECT u.id, @nu, 1 FROM users u ON DUPLICATE KEY UPDATE is_active = 1;

-- 2. job roles drop the personal permissions that Normal User already gives
UPDATE role_permissions rp
SET rp.is_active = 0
WHERE rp.role_id <> @nu AND rp.is_active = 1
  AND rp.permission_id IN (SELECT x.permission_id FROM (SELECT permission_id FROM role_permissions WHERE role_id = @nu AND is_active = 1) x);

-- 3. Budget Officer: view only, no change, of the limits on its own requests
UPDATE role_permissions rp JOIN permissions p ON p.id = rp.permission_id
SET rp.is_active = 0
WHERE rp.role_id = @bo AND p.permission_name IN ('update_tasks_month', 'update_cashflow_month', 'update_cashflow');

-- 4. planning setup -> AAS PC and Planning Officer
INSERT INTO role_permissions (role_id, permission_id, is_active)
SELECT r.id, p.id, 1 FROM permissions p JOIN (SELECT @aas AS id UNION SELECT @po) r
WHERE p.is_active = 1 AND p.permission_name IN ('view_tasks_month', 'update_tasks_month', 'view_cashflow_month', 'update_cashflow_month', 'view_cashflow', 'update_cashflow',
    'Lock/unlock budget', 'View departmental ceiling', 'Update departmental ceiling', 'View budget deadline', 'Update budget deadline')
ON DUPLICATE KEY UPDATE is_active = 1;

-- 5. administrators: administration only
UPDATE role_permissions rp JOIN permissions p ON p.id = rp.permission_id
SET rp.is_active = 0
WHERE rp.role_id IN (@sa, @super) AND p.permission_name IN (
    'view_tasks_month', 'update_tasks_month', 'view_cashflow_month', 'update_cashflow_month', 'view_cashflow', 'update_cashflow',
    'Lock/unlock budget', 'View departmental ceiling', 'Update departmental ceiling', 'View budget deadline', 'Update budget deadline');
-- (employee records: see migration_employees_to_admins.sql; Help Desk categories/contacts: see migration_helpdesk_config_to_admins.sql)

-- everyone whose permissions changed is asked to sign in again (their authorisation changed)
UPDATE users u SET u.auth_version = u.auth_version + 1
WHERE EXISTS (SELECT 1 FROM user_roles ur WHERE ur.user_id = u.id AND ur.is_active = 1 AND ur.role_id IN (@bo, @aas, @po, @sa, @super));

INSERT INTO audit_logs (user_id, event_type, description)
SELECT NULL, 'role_permissions.updated', 'Role redesign (least privilege): job roles hold only their job; Budget Officer cannot change Tasks Month / Cashflow; planning setup moved to AAS PC and Planning Officer; administrators hold administration only'
WHERE NOT EXISTS (SELECT 1 FROM audit_logs WHERE event_type = 'role_permissions.updated' AND description LIKE 'Role redesign (least privilege)%');
COMMIT;

-- check: job permissions per role after the redesign
SELECT r.role, COUNT(*) AS permissions FROM roles r JOIN role_permissions rp ON rp.role_id = r.id AND rp.is_active = 1 WHERE r.is_active = 1 GROUP BY r.role ORDER BY r.role;
SELECT COUNT(*) AS users_without_normal_user FROM users u WHERE NOT EXISTS (SELECT 1 FROM user_roles ur WHERE ur.user_id = u.id AND ur.role_id = @nu AND ur.is_active = 1);
