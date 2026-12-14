-- PRIMIS: usernames become the employee's check number.
-- Users then sign in with their check number; during the change-over the login page also accepts their email address.
-- Changing a username signs that user out (they sign in again with the same password).
-- Run once. Safe to run again: only accounts whose username differs from the check number are changed.

-- 1) Check first: this must return NO rows (a check number already used as another account's username).
SELECT u.id, u.username, e.check_no, other.id AS clashes_with_user
FROM users u JOIN employees e ON e.id = u.employee_id
JOIN users other ON other.username = TRIM(e.check_no) AND other.id <> u.id;

-- 2) Change the usernames and record it in the audit log.
START TRANSACTION;
INSERT INTO audit_logs (user_id, target_user_id, event_type, description)
SELECT NULL, u.id, 'user.username_changed', CONCAT('Username changed from ', u.username, ' to check number ', TRIM(e.check_no))
FROM users u JOIN employees e ON e.id = u.employee_id
WHERE TRIM(e.check_no) <> '' AND u.username <> TRIM(e.check_no);

UPDATE users u JOIN employees e ON e.id = u.employee_id
SET u.username = TRIM(e.check_no), u.auth_version = u.auth_version + 1
WHERE TRIM(e.check_no) <> '' AND u.username <> TRIM(e.check_no);
COMMIT;

-- 3) Should return 0.
SELECT COUNT(*) AS accounts_not_using_check_no FROM users u JOIN employees e ON e.id = u.employee_id WHERE u.username <> TRIM(e.check_no);
