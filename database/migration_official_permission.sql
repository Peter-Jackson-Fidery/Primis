-- Staff Permissions > Official Permission: requester -> HoS/HoU -> RAS (a HoS/HoU goes straight to the RAS).
-- Signatures are PNG files in storage/signatures/<user id>.png, uploaded by the System Administrator; each signed request keeps its own copy.

CREATE TABLE IF NOT EXISTS sp_official_permissions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  ref_no VARCHAR(20) NOT NULL,
  employee_id BIGINT UNSIGNED NOT NULL,
  requested_by BIGINT UNSIGNED NULL,
  department_id BIGINT UNSIGNED NULL,
  title_id BIGINT UNSIGNED NULL,
  status ENUM('Draft','With HoS/HoU','With RAS','Approved','Not approved','Cancelled') NOT NULL DEFAULT 'Draft',
  purpose VARCHAR(85) NOT NULL,
  days_requested SMALLINT UNSIGNED NOT NULL,
  start_date DATE NOT NULL,
  end_date DATE NOT NULL,
  place_to_go VARCHAR(60) NOT NULL,
  sponsor VARCHAR(60) NOT NULL,
  uses_car TINYINT(1) NOT NULL DEFAULT 0,
  car_number VARCHAR(20) NULL,
  handover_employee_id BIGINT UNSIGNED NOT NULL,
  handover_title_id BIGINT UNSIGNED NULL,
  file_name VARCHAR(250) NOT NULL,
  file_stored VARCHAR(60) NOT NULL,
  file_mime VARCHAR(60) NOT NULL,
  file_size INT UNSIGNED NOT NULL,
  signature_file VARCHAR(60) NULL,
  sent_at DATETIME NULL,
  direct_to_ras TINYINT(1) NOT NULL DEFAULT 0,
  hos_user_id BIGINT UNSIGNED NULL,
  hos_employee_id BIGINT UNSIGNED NULL,
  hos_title_id BIGINT UNSIGNED NULL,
  hos_decision ENUM('Aruhusiwe','Asiruhusiwe') NULL,
  hos_days SMALLINT UNSIGNED NULL,
  hos_start DATE NULL,
  hos_end DATE NULL,
  hos_reason VARCHAR(85) NULL,
  hos_signature VARCHAR(60) NULL,
  hos_at DATETIME NULL,
  ras_user_id BIGINT UNSIGNED NULL,
  ras_employee_id BIGINT UNSIGNED NULL,
  ras_title_id BIGINT UNSIGNED NULL,
  ras_decision ENUM('Nakubali','Sikubali') NULL,
  ras_days SMALLINT UNSIGNED NULL,
  ras_start DATE NULL,
  ras_end DATE NULL,
  ras_reason VARCHAR(85) NULL,
  ras_signature VARCHAR(60) NULL,
  ras_at DATETIME NULL,
  att_leave_id BIGINT UNSIGNED NULL,
  employee_seen TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_sp_op_ref (ref_no),
  KEY idx_sp_op_employee (employee_id, status),
  KEY idx_sp_op_queue (status, department_id),
  CONSTRAINT fk_sp_op_employee FOREIGN KEY (employee_id) REFERENCES employees (id) ON UPDATE CASCADE,
  CONSTRAINT fk_sp_op_handover FOREIGN KEY (handover_employee_id) REFERENCES employees (id) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sp_official_permission_history (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  permission_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NULL,
  action VARCHAR(60) NOT NULL,
  comment TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_sp_oph_permission (permission_id),
  CONSTRAINT fk_sp_oph_permission FOREIGN KEY (permission_id) REFERENCES sp_official_permissions (id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- an approved request becomes this type in Attendance; like Sick leave, it is never typed into Leaves & Absence
INSERT IGNORE INTO att_absence_types (name, proof_only, sort_order) VALUES ('Official permission', 1, 65);

INSERT INTO submenus (menu_id, submenu, sort_order, is_active)
  SELECT m.id, 'Official Permission', 2, 1 FROM menus m
  WHERE m.menu = 'Staff Permissions' AND NOT EXISTS (SELECT 1 FROM submenus s WHERE s.menu_id = m.id AND s.submenu = 'Official Permission');

INSERT INTO sub_submenus (submenu_id, sub_submenu, sort_order, is_active)
  SELECT s.id, x.name, x.ord, 1 FROM submenus s JOIN menus m ON m.id = s.menu_id AND m.menu = 'Staff Permissions'
  JOIN (SELECT 'My Official Permissions' AS name, 1 AS ord UNION ALL SELECT 'Recommendation', 2 UNION ALL SELECT 'RAS Approval', 3) x
  WHERE s.submenu = 'Official Permission' AND NOT EXISTS (SELECT 1 FROM sub_submenus ss WHERE ss.submenu_id = s.id AND ss.sub_submenu = x.name);

INSERT INTO permissions (menu_id, submenu_id, sub_submenu_id, permission_name, description, is_active)
  SELECT m.id, s.id, ss.id, x.perm, x.descr, 1
  FROM menus m JOIN submenus s ON s.menu_id = m.id AND s.submenu = 'Official Permission'
  JOIN sub_submenus ss ON ss.submenu_id = s.id
  JOIN (
    SELECT 'My Official Permissions' AS sub, 'Request official permission' AS perm, 'Request official permission to travel outside the work station and print the decided form.' AS descr
    UNION ALL SELECT 'Recommendation', 'Recommend official permission', 'As head of section / unit, recommend the official permission requests of your staff.'
    UNION ALL SELECT 'RAS Approval', 'Approve official permission', 'As Regional Administrative Secretary, approve or refuse official permission requests.'
  ) x ON x.sub = ss.sub_submenu
  WHERE m.menu = 'Staff Permissions' AND NOT EXISTS (SELECT 1 FROM permissions p WHERE p.permission_name = x.perm);

INSERT IGNORE INTO role_permissions (role_id, permission_id, is_active)
  SELECT r.id, p.id, 1 FROM roles r JOIN permissions p ON p.permission_name = 'Request official permission' WHERE r.is_active = 1;
INSERT IGNORE INTO role_permissions (role_id, permission_id, is_active)
  SELECT r.id, p.id, 1 FROM roles r JOIN permissions p ON p.permission_name = 'Recommend official permission' WHERE r.role = 'HoS/HoU';
INSERT IGNORE INTO role_permissions (role_id, permission_id, is_active)
  SELECT r.id, p.id, 1 FROM roles r JOIN permissions p ON p.permission_name = 'Approve official permission' WHERE r.role = 'RAS';
