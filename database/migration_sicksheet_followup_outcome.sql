-- PRIMIS migration (2026-11-30): what the Medical Officer granted at a follow-up visit.
-- The doctor can decide again at each visit: excuse duty, light duty or fit to resume. It is recorded with the accepted proof,
-- reaches Attendance like the first visit, and light duty is confirmed by the head of section. Safe to run more than once.
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sp_sicksheet_followups' AND COLUMN_NAME = 'ed_type');
SET @s := IF(@c = 0, "ALTER TABLE `sp_sicksheet_followups`
    ADD COLUMN `ed_type` enum('excuse','light','none') DEFAULT NULL COMMENT 'granted at this visit' AFTER `attended_date`,
    ADD COLUMN `ed_days` smallint(5) UNSIGNED DEFAULT NULL AFTER `ed_type`,
    ADD COLUMN `ed_start` date DEFAULT NULL AFTER `ed_days`,
    ADD COLUMN `ed_end` date DEFAULT NULL AFTER `ed_start`,
    ADD COLUMN `ed_restriction` varchar(500) DEFAULT NULL COMMENT 'light duty: what the employee must not do' AFTER `ed_end`,
    ADD COLUMN `head_ack_by` bigint(20) UNSIGNED DEFAULT NULL COMMENT 'head of section who confirmed the light duty' AFTER `ed_restriction`,
    ADD COLUMN `head_ack_at` datetime DEFAULT NULL AFTER `head_ack_by`,
    ADD CONSTRAINT `fk_sp_followup_head_ack` FOREIGN KEY (`head_ack_by`) REFERENCES `users` (`id`) ON DELETE SET NULL", 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
