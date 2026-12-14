-- PRIMIS: two read-only oversight roles.
--   M&E (Monitoring & Evaluation): Tasks Management across all departments - dashboard, progress monitoring, budget breakdown,
--     configurations and reports - VIEW / DOWNLOAD only.
--   Internal Auditor: everything M&E sees, plus Help Desk (dashboard, reports), Attendance (dashboard, daily, punch log, exceptions,
--     reports, setup), the Sick sheet and Official permission registers, and Settings > Employees, Financial Years and the audit trail -
--     VIEW / DOWNLOAD only.
--   Neither role can create, change, approve, pay or delete anything. Every person also keeps Normal User for self-service.
-- Safe to run again.

START TRANSACTION;
INSERT INTO roles (role, responsibilities, is_active)
SELECT 'M&E', 'Monitoring & Evaluation: follows the planning, budget, fund request and implementation progress of every department and its reports. View and download only - cannot create, change, approve or pay anything.', 1
WHERE NOT EXISTS (SELECT 1 FROM roles WHERE role = 'M&E');
INSERT INTO roles (role, responsibilities, is_active)
SELECT 'Internal Auditor', 'Internal audit: reviews Tasks Management, Help Desk, Attendance, Staff Permissions registers, employee records and the system audit trail. View and download only - cannot create, change, approve, pay or delete anything.', 1
WHERE NOT EXISTS (SELECT 1 FROM roles WHERE role = 'Internal Auditor');
SET @me := (SELECT id FROM roles WHERE role = 'M&E');
SET @ia := (SELECT id FROM roles WHERE role = 'Internal Auditor');

-- Tasks Management oversight: both roles
INSERT INTO role_permissions (role_id, permission_id, is_active)
SELECT r.id, p.id, 1 FROM permissions p JOIN (SELECT @me AS id UNION SELECT @ia) r
WHERE p.is_active = 1 AND p.permission_name IN ('view_tasks_dashboard', 'view_budget_progress', 'view_task_creation_progress', 'view_task_reporting_progress',
    'view_departmental_budget_utilisation', 'view_all_departmental_budgets', 'view_cashflow_month', 'view_tasks_month', 'view_cashflow',
    'view_departmental_ceiling', 'view_budget_deadline', 'view_task_reports', 'download_own_departmental_report', 'download_all_departmental_report')
ON DUPLICATE KEY UPDATE is_active = 1;

-- Internal Auditor only: the other modules
INSERT INTO role_permissions (role_id, permission_id, is_active)
SELECT @ia, p.id, 1 FROM permissions p
WHERE p.is_active = 1 AND p.permission_name IN ('view_helpdesk_dashboard', 'export_reports', 'view_hd_categories', 'view_hd_contacts',
    'view_attendance_dashboard', 'view_attendance', 'view_attendance_punches', 'view_attendance_exceptions', 'view_attendance_reports', 'export_attendance_reports',
    'view_att_devices', 'view_att_enrolments', 'view_att_schedules', 'view_att_holidays',
    'view_sick_sheet_register', 'export_sick_sheet_register', 'view_official_permission_register', 'export_official_permission_register',
    'view_audit_logs', 'view_employees', 'view_financial_years')
ON DUPLICATE KEY UPDATE is_active = 1;

INSERT INTO audit_logs (user_id, event_type, description)
SELECT NULL, 'role.created', 'Created read-only roles M&E (Tasks Management oversight) and Internal Auditor (Tasks, Help Desk, Attendance, Staff Permissions registers, employees, audit trail)'
WHERE NOT EXISTS (SELECT 1 FROM audit_logs WHERE event_type = 'role.created' AND description LIKE 'Created read-only roles M&E%');
COMMIT;

SELECT r.role, COUNT(*) AS permissions, GROUP_CONCAT(p.permission_name ORDER BY p.permission_name SEPARATOR ', ') AS list
FROM roles r JOIN role_permissions rp ON rp.role_id = r.id AND rp.is_active = 1 JOIN permissions p ON p.id = rp.permission_id
WHERE r.role IN ('M&E', 'Internal Auditor') GROUP BY r.role;
SELECT r.role, p.permission_name FROM roles r JOIN role_permissions rp ON rp.role_id = r.id AND rp.is_active = 1 JOIN permissions p ON p.id = rp.permission_id
WHERE r.role IN ('M&E', 'Internal Auditor') AND p.permission_name NOT REGEXP '^(view|download|export)_';
