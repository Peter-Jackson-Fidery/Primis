-- PRIMIS migration (2026-10-30): the employee's explanation for days away before the hospital visit.
-- The form proves only the day seen. Days lost because the HRO had not signed yet are covered automatically; days after signing
-- count as absent unless the HRO accepts this explanation and ticks them when recording the excuse duty. Safe to run more than once.
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sp_sicksheets' AND COLUMN_NAME = 'wait_explanation');
SET @s := IF(@c = 0, "ALTER TABLE `sp_sicksheets` ADD COLUMN `wait_explanation` varchar(500) DEFAULT NULL COMMENT 'employee: why he/she was away before the day seen at the health facility' AFTER `seen_date`", 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
