-- PRIMIS migration (2026-10-30): the days the employee says he/she was away before the hospital visit.
-- Ticked when uploading the form, from the working days the HRO may excuse; wait_explanation holds the reason. The HRO still decides
-- each day when recording the medical outcome: nothing goes to Attendance from this. Safe to run more than once.
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sp_sicksheets' AND COLUMN_NAME = 'wait_claimed');
SET @s := IF(@c = 0, "ALTER TABLE `sp_sicksheets` ADD COLUMN `wait_claimed` varchar(40) DEFAULT NULL COMMENT 'days ticked by the employee, comma separated YYYY-MM-DD' AFTER `wait_explanation`", 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
