-- Tasks Management > Progress Monitoring > Department Budget Breakdown (public/budget-breakdown.php).
-- Read-only, line-by-line budget of any department (objective > target > activity > GFS line) with budget, consumed and balance.
-- Given to AAS PC; RAS, Chief Accountant or others get it in Settings > Role permissions. Safe to run more than once.
INSERT INTO sub_submenus (submenu_id, sub_submenu, sort_order, is_active)
  SELECT s.id, 'Department Budget Breakdown', 5, 1 FROM submenus s JOIN menus m ON m.id = s.menu_id AND m.menu = 'Tasks Management'
  WHERE s.submenu = 'Progress Monitoring' AND NOT EXISTS (SELECT 1 FROM sub_submenus ss WHERE ss.submenu_id = s.id AND ss.sub_submenu = 'Department Budget Breakdown');

INSERT INTO permissions (menu_id, submenu_id, sub_submenu_id, permission_name, description, is_active)
  SELECT m.id, s.id, ss.id, 'View all departmental budgets', 'View the detailed budget lines (objective, target, activity, GFS code) of every department, read only, and download them.', 1
  FROM menus m JOIN submenus s ON s.menu_id = m.id AND s.submenu = 'Progress Monitoring'
  JOIN sub_submenus ss ON ss.submenu_id = s.id AND ss.sub_submenu = 'Department Budget Breakdown'
  WHERE m.menu = 'Tasks Management' AND NOT EXISTS (SELECT 1 FROM permissions p WHERE p.permission_name = 'View all departmental budgets');

INSERT IGNORE INTO role_permissions (role_id, permission_id, is_active)
  SELECT r.id, p.id, 1 FROM roles r JOIN permissions p ON p.permission_name = 'View all departmental budgets'
  WHERE r.role = 'AAS PC'
  AND NOT EXISTS (SELECT 1 FROM role_permissions rp WHERE rp.role_id = r.id AND rp.permission_id = p.id);
