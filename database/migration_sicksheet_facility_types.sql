-- PRIMIS migration (2026-10-29): Sicksheet
--  * health facility types become a table (sp_facility_types) that every sick sheet points to
--  * sick sheet numbers follow the ticket number format: SS/2026/0001 -> SS-2026-00001
-- For a database that already ran migration_sicksheet.sql before this change. Safe to run more than once.

CREATE TABLE IF NOT EXISTS `sp_facility_types` (
  `id` tinyint(3) UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` varchar(60) NOT NULL,
  `sort_order` tinyint(3) UNSIGNED NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sp_facility_type` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `sp_facility_types` (`id`, `name`, `sort_order`) VALUES
(1, 'Hospital', 1), (2, 'Rural Health Centre', 2), (3, 'Clinic', 3), (4, 'Dispensary', 4);

ALTER TABLE `sp_sicksheets` ADD COLUMN IF NOT EXISTS `facility_type_id` tinyint(3) UNSIGNED NULL AFTER `facility_name`;
-- existing sheets: the old text column gives the type
SET @has_old := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sp_sicksheets' AND COLUMN_NAME = 'facility_type');
SET @sql := IF(@has_old > 0, 'UPDATE `sp_sicksheets` s JOIN `sp_facility_types` f ON f.`name` = s.`facility_type` SET s.`facility_type_id` = f.`id` WHERE s.`facility_type_id` IS NULL', 'DO 0');
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;
ALTER TABLE `sp_sicksheets` MODIFY `facility_type_id` tinyint(3) UNSIGNED NOT NULL;
ALTER TABLE `sp_sicksheets` ADD KEY IF NOT EXISTS `idx_sp_sicksheet_facility_type` (`facility_type_id`);
ALTER TABLE `sp_sicksheets` ADD CONSTRAINT `fk_sp_sicksheet_facility_type` FOREIGN KEY IF NOT EXISTS (`facility_type_id`) REFERENCES `sp_facility_types` (`id`);
ALTER TABLE `sp_sicksheets` DROP COLUMN IF EXISTS `facility_type`;

-- SS/2026/0001 -> SS-2026-00001 (the ticket format HD-2026-00001)
UPDATE `sp_sicksheets`
   SET `sheet_no` = CONCAT('SS-', SUBSTRING_INDEX(SUBSTRING_INDEX(`sheet_no`, '/', 2), '/', -1), '-', LPAD(SUBSTRING_INDEX(`sheet_no`, '/', -1), 5, '0'))
 WHERE `sheet_no` LIKE 'SS/%';
ALTER TABLE `sp_sicksheets` MODIFY `sheet_no` varchar(20) NOT NULL COMMENT 'SS-<year>-<number>, like ticket numbers HD-<year>-<number>';
