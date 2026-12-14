-- Employees may update their own details once (Profile > Update my information); afterwards only the administrator can.
-- self_updated_at: when the employee used that one update (NULL = not used yet, or unlocked again by the administrator).
-- Safe to run more than once.
SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'employees' AND COLUMN_NAME = 'self_updated_at');
SET @sql := IF(@has = 0, 'ALTER TABLE employees ADD COLUMN self_updated_at DATETIME NULL DEFAULT NULL AFTER is_active', 'SELECT ''self_updated_at already exists''');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;
