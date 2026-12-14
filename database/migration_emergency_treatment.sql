-- PRIMIS migration (2026-10-29): Staff Permissions > Sicksheet > Emergency Treatment
-- Treatment without a sick sheet (accident, sudden serious illness): the employee goes to hospital first and the employer is
-- told afterwards. The employee (or the HRO for him/her) reports it and uploads the hospital document (admission note,
-- discharge summary, medical certificate); the HRO checks it. Like a sick sheet, the days count as absent until the document
-- is accepted, then the dates on it become Sick leave in Attendance. Safe to run more than once.

CREATE TABLE IF NOT EXISTS `sp_emergencies` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `ref_no` varchar(20) NOT NULL COMMENT 'EM-<year>-<number>',
  `employee_id` bigint(20) UNSIGNED NOT NULL,
  `reported_by` bigint(20) UNSIGNED DEFAULT NULL COMMENT 'users.id: the employee, or the HRO reporting for him/her',
  `department_id` bigint(20) UNSIGNED DEFAULT NULL,
  `facility_name` varchar(120) NOT NULL,
  `facility_type_id` tinyint(3) UNSIGNED NOT NULL,
  `from_date` date NOT NULL COMMENT 'first day away (day of the emergency)',
  `to_date` date NOT NULL COMMENT 'last day away, as reported',
  `description` varchar(1000) NOT NULL COMMENT 'what happened',
  `document_due` date NOT NULL COMMENT 'the hospital document is expected by this day (7 days after the last day away)',
  `status` enum('Waiting for document','Document submitted','Accepted','Not accepted','Cancelled') NOT NULL DEFAULT 'Waiting for document',
  `submitted_at` datetime DEFAULT NULL,
  `accepted_from` date DEFAULT NULL COMMENT 'dates confirmed by the hospital document',
  `accepted_to` date DEFAULT NULL,
  `decided_by` bigint(20) UNSIGNED DEFAULT NULL,
  `decided_at` datetime DEFAULT NULL,
  `att_leave_id` bigint(20) UNSIGNED DEFAULT NULL COMMENT 'Sick leave written to Attendance when accepted',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sp_emergency_no` (`ref_no`),
  KEY `idx_sp_emergency_employee` (`employee_id`, `status`),
  KEY `idx_sp_emergency_status` (`status`),
  KEY `idx_sp_emergency_dates` (`from_date`, `to_date`),
  CONSTRAINT `fk_sp_emergency_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_sp_emergency_reporter` FOREIGN KEY (`reported_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_sp_emergency_decider` FOREIGN KEY (`decided_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_sp_emergency_department` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_sp_emergency_facility_type` FOREIGN KEY (`facility_type_id`) REFERENCES `sp_facility_types` (`id`),
  CONSTRAINT `fk_sp_emergency_leave` FOREIGN KEY (`att_leave_id`) REFERENCES `att_leaves` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sp_emergency_attachments` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `emergency_id` bigint(20) UNSIGNED NOT NULL,
  `original_name` varchar(255) NOT NULL,
  `stored_name` varchar(80) NOT NULL,
  `mime_type` varchar(100) NOT NULL,
  `file_size` int(10) UNSIGNED NOT NULL,
  `uploaded_by` bigint(20) UNSIGNED DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_sp_emergency_att` (`emergency_id`),
  CONSTRAINT `fk_sp_emergency_att` FOREIGN KEY (`emergency_id`) REFERENCES `sp_emergencies` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sp_emergency_att_user` FOREIGN KEY (`uploaded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sp_emergency_history` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `emergency_id` bigint(20) UNSIGNED NOT NULL,
  `user_id` bigint(20) UNSIGNED DEFAULT NULL,
  `action` varchar(40) NOT NULL,
  `comment` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_sp_emergency_hist` (`emergency_id`),
  CONSTRAINT `fk_sp_emergency_hist` FOREIGN KEY (`emergency_id`) REFERENCES `sp_emergencies` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sp_emergency_hist_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- e-mails of emergencies share the sick sheet e-mail log: one of sicksheet_id / emergency_id is set
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sp_sicksheet_emails' AND COLUMN_NAME = 'emergency_id');
SET @s := IF(@c = 0, 'ALTER TABLE `sp_sicksheet_emails` MODIFY `sicksheet_id` bigint(20) UNSIGNED NULL, ADD COLUMN `emergency_id` bigint(20) UNSIGNED NULL AFTER `sicksheet_id`, ADD KEY `idx_ss_email_emergency` (`emergency_id`), ADD CONSTRAINT `fk_ss_email_emergency` FOREIGN KEY (`emergency_id`) REFERENCES `sp_emergencies` (`id`) ON DELETE CASCADE', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- ---------------------------------------------------------------- menu: Staff Permissions > Sicksheet > Emergency Treatment (before Register)
UPDATE `sub_submenus` ss JOIN `submenus` s ON s.`id` = ss.`submenu_id` AND s.`submenu` = 'Sicksheet'
  SET ss.`sort_order` = 5 WHERE ss.`sub_submenu` = 'Register';
INSERT IGNORE INTO `sub_submenus` (`submenu_id`, `sub_submenu`, `sort_order`, `is_active`)
  SELECT s.`id`, 'Emergency Treatment', 4, 1 FROM `submenus` s JOIN `menus` m ON m.`id` = s.`menu_id` AND m.`menu` = 'Staff Permissions'
  WHERE s.`submenu` = 'Sicksheet';

INSERT IGNORE INTO `permissions` (`menu_id`, `submenu_id`, `sub_submenu_id`, `permission_name`, `description`, `is_active`)
  SELECT m.`id`, s.`id`, ss.`id`, x.`perm`, x.`descr`, 1
  FROM `menus` m JOIN `submenus` s ON s.`menu_id` = m.`id` AND s.`submenu` = 'Sicksheet'
  JOIN `sub_submenus` ss ON ss.`submenu_id` = s.`id` AND ss.`sub_submenu` = 'Emergency Treatment'
  JOIN (
    SELECT 'Report emergency treatment' AS `perm`, 'Report your own emergency treatment and upload the hospital document.' AS `descr`
    UNION ALL SELECT 'Record emergency treatment', 'Report emergency treatment for any employee, check the hospital document and accept it as Sick leave or not.'
  ) x
  WHERE m.`menu` = 'Staff Permissions';

-- every employee reports his/her own emergency; the Human Resource Officer handles them all
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`, `is_active`)
  SELECT r.`id`, p.`id`, 1 FROM `roles` r JOIN `permissions` p ON p.`permission_name` = 'Report emergency treatment' WHERE r.`is_active` = 1;
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`, `is_active`)
  SELECT r.`id`, p.`id`, 1 FROM `roles` r JOIN `permissions` p ON p.`permission_name` = 'Record emergency treatment' WHERE r.`role` = 'HRO';
