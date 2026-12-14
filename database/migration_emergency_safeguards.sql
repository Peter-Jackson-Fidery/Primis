-- PRIMIS migration (2026-10-29): Emergency Treatment safeguards, so it does not become a way around the sick sheet.
--  * notice_date: the day the employer was first told (phone call to the supervisor / HRO); later than the next working day = late notice
--  * document_type: only emergency documents (admission/discharge, casualty / emergency department, accident report with the medical note)
--  * new outcome 'Sick sheet required': planned treatment that should have used a sick sheet; the days stay absent
--  * late_reason: why the HRO accepted a late notice
-- Safe to run more than once.
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sp_emergencies' AND COLUMN_NAME = 'notice_date');
SET @s := IF(@c = 0, "ALTER TABLE `sp_emergencies`
    ADD COLUMN `notice_date` date DEFAULT NULL COMMENT 'day the employer was first informed' AFTER `to_date`,
    ADD COLUMN `document_type` enum('admission','casualty','accident') DEFAULT NULL COMMENT 'admission/discharge summary, casualty note, accident report with the medical note' AFTER `notice_date`,
    ADD COLUMN `late_reason` varchar(500) DEFAULT NULL COMMENT 'why a late notice was accepted' AFTER `accepted_to`,
    MODIFY `status` enum('Waiting for document','Document submitted','Accepted','Not accepted','Sick sheet required','Cancelled') NOT NULL DEFAULT 'Waiting for document'", 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
UPDATE `sp_emergencies` SET `notice_date` = DATE(`created_at`) WHERE `notice_date` IS NULL;
UPDATE `sp_emergencies` SET `document_type` = 'admission' WHERE `document_type` IS NULL;
