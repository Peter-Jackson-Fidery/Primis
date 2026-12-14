-- PRIMIS: attendance setup (devices, sync, enrolments, schedules) belongs to the administrators; holidays stay with HRO.
--   HRO loses sync_attendance, view_att_devices and view/add/edit/deactivate enrolments and schedules.
--   System Administrator and Super Administrator hold view/add/edit/deactivate enrolments and schedules
--   (they already hold sync_attendance and the device permissions).
--   Holidays: HRO holds view/add/edit/deactivate; the administrators do not.
--   HRO keeps holidays, leaves & absence, exceptions/corrections, punch log (view), dashboard and reports.
-- Every change is written to the audit log. Safe to run again.

START TRANSACTION;
SET @hro   := (SELECT id FROM roles WHERE role = 'HRO');
SET @sa    := (SELECT id FROM roles WHERE role = 'System Administrator');
SET @super := (SELECT id FROM roles WHERE role = 'Super Administrator');

UPDATE role_permissions rp JOIN permissions p ON p.id = rp.permission_id
SET rp.is_active = 0
WHERE rp.role_id = @hro AND p.permission_name IN ('sync_attendance', 'view_att_devices',
    'view_att_enrolments', 'add_att_enrolments', 'edit_att_enrolments', 'deactivate_att_enrolments',
    'view_att_schedules', 'add_att_schedules', 'edit_att_schedules', 'deactivate_att_schedules');

INSERT INTO role_permissions (role_id, permission_id, is_active)
SELECT r.id, p.id, 1 FROM permissions p JOIN (SELECT @sa AS id UNION SELECT @super) r
WHERE p.is_active = 1 AND p.permission_name IN (
    'view_att_enrolments', 'add_att_enrolments', 'edit_att_enrolments', 'deactivate_att_enrolments',
    'view_att_schedules', 'add_att_schedules', 'edit_att_schedules', 'deactivate_att_schedules')
ON DUPLICATE KEY UPDATE is_active = 1;

-- punch log: the administrators already open it through sync_attendance; the view permission is given too so the matrix shows it
INSERT INTO role_permissions (role_id, permission_id, is_active)
SELECT r.id, p.id, 1 FROM permissions p JOIN (SELECT @sa AS id UNION SELECT @super) r
WHERE p.is_active = 1 AND p.permission_name = 'view_attendance_punches'
ON DUPLICATE KEY UPDATE is_active = 1;

-- holidays: HRO only
UPDATE role_permissions rp JOIN permissions p ON p.id = rp.permission_id
SET rp.is_active = 0
WHERE rp.role_id IN (@sa, @super) AND p.permission_name IN ('view_att_holidays', 'add_att_holidays', 'edit_att_holidays', 'deactivate_att_holidays');
INSERT INTO role_permissions (role_id, permission_id, is_active)
SELECT @hro, p.id, 1 FROM permissions p
WHERE p.is_active = 1 AND p.permission_name IN ('view_att_holidays', 'add_att_holidays', 'edit_att_holidays', 'deactivate_att_holidays')
ON DUPLICATE KEY UPDATE is_active = 1;

-- holders of the changed roles sign in again (their authorisation changed)
UPDATE users u SET u.auth_version = u.auth_version + 1
WHERE EXISTS (SELECT 1 FROM user_roles ur WHERE ur.user_id = u.id AND ur.is_active = 1 AND ur.role_id IN (@hro, @sa, @super));

INSERT INTO audit_logs (user_id, event_type, description)
SELECT NULL, 'role_permissions.updated', 'Attendance setup moved to administrators: HRO no longer syncs devices, views devices or manages enrolments and schedules; System Administrator and Super Administrator hold enrolments and schedules'
WHERE NOT EXISTS (SELECT 1 FROM audit_logs WHERE event_type = 'role_permissions.updated' AND description LIKE 'Attendance setup moved to administrators%');
INSERT INTO audit_logs (user_id, event_type, description)
SELECT NULL, 'role_permissions.updated', 'Attendance holidays kept with HRO: HRO views/adds/edits/deactivates holidays; System Administrator and Super Administrator do not'
WHERE NOT EXISTS (SELECT 1 FROM audit_logs WHERE event_type = 'role_permissions.updated' AND description LIKE 'Attendance holidays kept with HRO%');
COMMIT;

SELECT p.permission_name, GROUP_CONCAT(r.role ORDER BY r.role SEPARATOR ', ') AS holders
FROM permissions p LEFT JOIN role_permissions rp ON rp.permission_id = p.id AND rp.is_active = 1 LEFT JOIN roles r ON r.id = rp.role_id
WHERE p.permission_name LIKE '%att\_%' GROUP BY p.id ORDER BY p.permission_name;
