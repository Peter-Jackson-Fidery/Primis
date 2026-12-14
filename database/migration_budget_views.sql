-- PRIMIS: budget views.
--   AAS PC and Planning Officer see Progress Monitoring > Budget Creation again (view_budget_progress, view only;
--   lock / unlock stays with the administrators).
--   RAS and Chief Accountant see Progress Monitoring > Department Budget Breakdown (view_all_departmental_budgets).
--   (Cashflow: a view-only holder - Budget Officer - now sees only his/her own department; that is in public/tasksmis-cashflow.php.)
-- Every change is written to the audit log. Safe to run again.

START TRANSACTION;
SET @aas := (SELECT id FROM roles WHERE role = 'AAS PC');
SET @po  := (SELECT id FROM roles WHERE role = 'Planning Officer');
SET @ras := (SELECT id FROM roles WHERE role = 'RAS');
SET @ca  := (SELECT id FROM roles WHERE role = 'Chief Accountant');

INSERT INTO role_permissions (role_id, permission_id, is_active)
SELECT r.id, p.id, 1 FROM permissions p JOIN (SELECT @aas AS id UNION SELECT @po) r
WHERE p.is_active = 1 AND p.permission_name IN ('view_budget_progress', 'view_departmental_ceiling', 'view_budget_deadline')
ON DUPLICATE KEY UPDATE is_active = 1;
-- (AAS PC and Planning Officer: Budget Creation, Budget Ceiling and Budget Deadline are view only; changing them stays with the administrators)

INSERT INTO role_permissions (role_id, permission_id, is_active)
SELECT r.id, p.id, 1 FROM permissions p JOIN (SELECT @ras AS id UNION SELECT @ca) r
WHERE p.is_active = 1 AND p.permission_name = 'view_all_departmental_budgets'
ON DUPLICATE KEY UPDATE is_active = 1;

UPDATE users u SET u.auth_version = u.auth_version + 1
WHERE EXISTS (SELECT 1 FROM user_roles ur WHERE ur.user_id = u.id AND ur.is_active = 1 AND ur.role_id IN (@aas, @po, @ras, @ca));

INSERT INTO audit_logs (user_id, event_type, description)
SELECT NULL, 'role_permissions.updated', 'Budget views: AAS PC and Planning Officer view Budget Creation progress again (lock stays with administrators); RAS and Chief Accountant view Department Budget Breakdown'
WHERE NOT EXISTS (SELECT 1 FROM audit_logs WHERE event_type = 'role_permissions.updated' AND description LIKE 'Budget views:%');
INSERT INTO audit_logs (user_id, event_type, description)
SELECT NULL, 'role_permissions.updated', 'Budget views (2): AAS PC and Planning Officer view Budget Ceiling and Budget Deadline (view only; changes stay with administrators)'
WHERE NOT EXISTS (SELECT 1 FROM audit_logs WHERE event_type = 'role_permissions.updated' AND description LIKE 'Budget views (2):%');
COMMIT;

SELECT p.permission_name, GROUP_CONCAT(r.role ORDER BY r.role SEPARATOR ', ') AS holders
FROM permissions p LEFT JOIN role_permissions rp ON rp.permission_id = p.id AND rp.is_active = 1 LEFT JOIN roles r ON r.id = rp.role_id
WHERE p.permission_name IN ('view_budget_progress', 'lock_unlock_budget', 'view_all_departmental_budgets', 'view_cashflow', 'update_cashflow') GROUP BY p.id ORDER BY p.permission_name;
