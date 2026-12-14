-- Staff Permissions > Official Permission > Register: every request with its decision and report, with PDF / Excel downloads.
-- Given to the Human Resource Officer, like the Sick Sheet Register; other roles get it in Settings > Role permissions.
INSERT INTO sub_submenus (submenu_id, sub_submenu, sort_order, is_active)
  SELECT s.id, 'Register', 4, 1 FROM submenus s JOIN menus m ON m.id = s.menu_id AND m.menu = 'Staff Permissions'
  WHERE s.submenu = 'Official Permission' AND NOT EXISTS (SELECT 1 FROM sub_submenus ss WHERE ss.submenu_id = s.id AND ss.sub_submenu = 'Register');

INSERT INTO permissions (menu_id, submenu_id, sub_submenu_id, permission_name, description, is_active)
  SELECT m.id, s.id, ss.id, x.perm, x.descr, 1
  FROM menus m JOIN submenus s ON s.menu_id = m.id AND s.submenu = 'Official Permission'
  JOIN sub_submenus ss ON ss.submenu_id = s.id AND ss.sub_submenu = 'Register'
  JOIN (
    SELECT 'View official permission register' AS perm, 'View every official permission request with its decision, days and report.' AS descr
    UNION ALL SELECT 'Export official permission register', 'Download the official permission register as PDF or Excel.'
  ) x
  WHERE m.menu = 'Staff Permissions' AND NOT EXISTS (SELECT 1 FROM permissions p WHERE p.permission_name = x.perm);

INSERT IGNORE INTO role_permissions (role_id, permission_id, is_active)
  SELECT r.id, p.id, 1 FROM roles r JOIN permissions p ON p.permission_name IN ('View official permission register', 'Export official permission register')
  WHERE r.role = 'HRO';
