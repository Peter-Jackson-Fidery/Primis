-- PRIMIS: reopen ONE department's budget creation after the budget deadline, as an exception.
--   tasksmis_budget_locks.reopen_until: while it is in the future (and the department is not locked) that department may create,
--   edit and delete budget lines although the creation deadline has passed. Every other department stays closed.
--   It ends by itself at that time, or earlier when an administrator ends it or locks the department.
--   unlocked_by / unlocked_at record who reopened it and when; every step is in the audit log.
-- Safe to run again.

SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tasksmis_budget_locks' AND COLUMN_NAME = 'reopen_until');
SET @sql := IF(@has = 0, 'ALTER TABLE tasksmis_budget_locks ADD COLUMN reopen_until DATETIME NULL DEFAULT NULL COMMENT ''after the deadline: this department may change its budget until this time'' AFTER unlocked_at', 'SELECT ''reopen_until already exists''');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SHOW COLUMNS FROM tasksmis_budget_locks;
