-- Official Permission: after approval the employee attaches a report of being outside the office. Attendance shows Official permission only when the approver accepts it.
-- report_status: NULL = not attached yet, Submitted, Accepted, Returned, Not needed (approved before reports were required).

ALTER TABLE sp_official_permissions
  ADD COLUMN report_status VARCHAR(20) NULL DEFAULT NULL,
  ADD COLUMN report_name VARCHAR(255) NULL DEFAULT NULL,
  ADD COLUMN report_stored VARCHAR(100) NULL DEFAULT NULL,
  ADD COLUMN report_mime VARCHAR(100) NULL DEFAULT NULL,
  ADD COLUMN report_size INT NULL DEFAULT NULL,
  ADD COLUMN report_at DATETIME NULL DEFAULT NULL,
  ADD COLUMN report_checked_by INT NULL DEFAULT NULL,
  ADD COLUMN report_checked_at DATETIME NULL DEFAULT NULL,
  ADD COLUMN report_reason VARCHAR(255) NULL DEFAULT NULL;

UPDATE sp_official_permissions SET report_status = 'Not needed' WHERE status = 'Approved';
