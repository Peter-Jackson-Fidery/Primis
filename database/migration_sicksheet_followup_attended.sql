-- PRIMIS migration (2026-11-30): the day the employee actually attended a follow-up visit.
-- It can differ from the planned day. The employee states it with the proof, the HRO checks it against the proof and may correct it,
-- and only that day becomes Sick leave when the proof is accepted. Safe to run more than once.
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sp_sicksheet_followups' AND COLUMN_NAME = 'attended_date');
SET @s := IF(@c = 0, "ALTER TABLE `sp_sicksheet_followups` ADD COLUMN `attended_date` date DEFAULT NULL COMMENT 'the day actually attended, from the proof' AFTER `visit_date`", 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
