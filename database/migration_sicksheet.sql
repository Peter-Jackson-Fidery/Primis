-- PRIMIS migration (2026-10-28): Staff Permissions > Sicksheet
-- Sick Sheet Form (APPENDIX K/III, Standing Order K.11): the employee requests a sick sheet, the HRO authorises it
-- (valid for three months), the employee prints it, attends treatment and uploads the completed form, and the HRO
-- records the excuse duty / light duty granted by the Medical Officer in Charge.
-- Safe to run more than once.

-- ---------------------------------------------------------------- tables
CREATE TABLE IF NOT EXISTS `sp_sicksheet_statuses` (
  `id` tinyint(3) UNSIGNED NOT NULL,
  `status` varchar(40) NOT NULL,
  `seen_by_role` varchar(60) NOT NULL DEFAULT '',
  `description` varchar(255) NOT NULL DEFAULT '',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sp_sicksheet_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `sp_sicksheet_statuses` (`id`, `status`, `seen_by_role`, `description`) VALUES
(1, 'Pending Authorization', 'HRO', 'The sick sheet request is waiting for the Human Resource Officer to authorise it.'),
(2, 'Authorized', 'Employee', 'Authorised by the HRO and valid for three months: print it, attend treatment and upload the completed form.'),
(3, 'Form Returned', 'HRO', 'The completed form signed by the Medical Officer in Charge was uploaded: the HRO records the excuse duty.'),
(4, 'Completed', 'Employee', 'The excuse duty / light duty granted has been recorded. The sick sheet is closed.'),
(5, 'Rejected', 'Employee', 'The HRO did not authorise the request. The reason is given in the history.'),
(6, 'Cancelled', 'Employee', 'The employee withdrew the request before it was authorised.'),
(7, 'Replaced', 'Employee', 'Replaced by a sick sheet to another health facility (change of facility authorised by the HRO). No longer valid.');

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

CREATE TABLE IF NOT EXISTS `sp_sicksheets` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `sheet_no` varchar(20) NOT NULL COMMENT 'SS-<year>-<number>, like ticket numbers HD-<year>-<number>',
  `employee_id` bigint(20) UNSIGNED NOT NULL,
  `requested_by` bigint(20) UNSIGNED DEFAULT NULL COMMENT 'users.id of the requester',
  `department_id` bigint(20) UNSIGNED DEFAULT NULL COMMENT 'department of the employee when the request was made',
  `title_id` bigint(20) UNSIGNED DEFAULT NULL COMMENT 'designation of the employee when the request was made',
  `patient_title` enum('Mr.','Mrs.','Miss.') NOT NULL,
  `facility_name` varchar(120) NOT NULL,
  `facility_type_id` tinyint(3) UNSIGNED NOT NULL,
  `request_note` varchar(500) DEFAULT NULL,
  `replaces_id` bigint(20) UNSIGNED DEFAULT NULL COMMENT 'change of facility: the authorised sheet this request replaces',
  `status_id` tinyint(3) UNSIGNED NOT NULL DEFAULT 1,
  `authorized_by` bigint(20) UNSIGNED DEFAULT NULL,
  `authorized_at` datetime DEFAULT NULL,
  `valid_until` datetime DEFAULT NULL,
  `station` varchar(120) DEFAULT NULL,
  `office` varchar(160) DEFAULT NULL,
  `form_returned_at` datetime DEFAULT NULL,
  `ed_type` enum('excuse','light','none') DEFAULT NULL COMMENT 'excuse duty, light duty, or fit to resume (no days)',
  `ed_days` smallint(5) UNSIGNED DEFAULT NULL,
  `ed_start` date DEFAULT NULL,
  `ed_end` date DEFAULT NULL,
  `ed_recorded_by` bigint(20) UNSIGNED DEFAULT NULL,
  `ed_recorded_at` datetime DEFAULT NULL,
  `att_leave_id` bigint(20) UNSIGNED DEFAULT NULL COMMENT 'Sick leave written to Attendance for the excuse duty',
  `employee_seen` tinyint(1) NOT NULL DEFAULT 1 COMMENT '0 = a change the employee has not opened yet (bell)',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sp_sicksheet_no` (`sheet_no`),
  KEY `idx_sp_sicksheet_employee` (`employee_id`, `status_id`),
  KEY `idx_sp_sicksheet_status` (`status_id`),
  KEY `idx_sp_sicksheet_created` (`created_at`),
  KEY `idx_sp_sicksheet_facility_type` (`facility_type_id`),
  KEY `idx_sp_sicksheet_replaces` (`replaces_id`),
  CONSTRAINT `fk_sp_sicksheet_replaces` FOREIGN KEY (`replaces_id`) REFERENCES `sp_sicksheets` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_sp_sicksheet_facility_type` FOREIGN KEY (`facility_type_id`) REFERENCES `sp_facility_types` (`id`),
  CONSTRAINT `fk_sp_sicksheet_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_sp_sicksheet_status` FOREIGN KEY (`status_id`) REFERENCES `sp_sicksheet_statuses` (`id`),
  CONSTRAINT `fk_sp_sicksheet_requester` FOREIGN KEY (`requested_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_sp_sicksheet_authorizer` FOREIGN KEY (`authorized_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_sp_sicksheet_ed_user` FOREIGN KEY (`ed_recorded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_sp_sicksheet_department` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_sp_sicksheet_title` FOREIGN KEY (`title_id`) REFERENCES `titles` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_sp_sicksheet_leave` FOREIGN KEY (`att_leave_id`) REFERENCES `att_leaves` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sp_sicksheet_attachments` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `sicksheet_id` bigint(20) UNSIGNED NOT NULL,
  `original_name` varchar(255) NOT NULL,
  `stored_name` varchar(80) NOT NULL,
  `mime_type` varchar(100) NOT NULL,
  `file_size` int(10) UNSIGNED NOT NULL,
  `uploaded_by` bigint(20) UNSIGNED DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_sp_sicksheet_att` (`sicksheet_id`),
  CONSTRAINT `fk_sp_sicksheet_att_sheet` FOREIGN KEY (`sicksheet_id`) REFERENCES `sp_sicksheets` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sp_sicksheet_att_user` FOREIGN KEY (`uploaded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sp_sicksheet_history` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `sicksheet_id` bigint(20) UNSIGNED NOT NULL,
  `user_id` bigint(20) UNSIGNED DEFAULT NULL,
  `action` varchar(40) NOT NULL,
  `comment` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_sp_sicksheet_hist` (`sicksheet_id`),
  CONSTRAINT `fk_sp_sicksheet_hist_sheet` FOREIGN KEY (`sicksheet_id`) REFERENCES `sp_sicksheets` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sp_sicksheet_hist_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------- menu: Staff Permissions > Sicksheet > 4 sub-submenus
INSERT IGNORE INTO `menus` (`menu`, `sort_order`, `is_active`) VALUES ('Staff Permissions', 7, 1);
INSERT IGNORE INTO `submenus` (`menu_id`, `submenu`, `sort_order`, `is_active`)
  SELECT m.`id`, 'Sicksheet', 1, 1 FROM `menus` m WHERE m.`menu` = 'Staff Permissions';
INSERT IGNORE INTO `sub_submenus` (`submenu_id`, `sub_submenu`, `sort_order`, `is_active`)
  SELECT s.`id`, x.`name`, x.`ord`, 1
  FROM `submenus` s JOIN `menus` m ON m.`id` = s.`menu_id` AND m.`menu` = 'Staff Permissions'
  JOIN (SELECT 'My Sick Sheets' AS `name`, 1 AS `ord` UNION ALL SELECT 'Authorization', 2 UNION ALL SELECT 'Excuse Duty', 3 UNION ALL SELECT 'Register', 4) x
  WHERE s.`submenu` = 'Sicksheet';

-- ---------------------------------------------------------------- permissions (one set per sub-submenu)
INSERT IGNORE INTO `permissions` (`menu_id`, `submenu_id`, `sub_submenu_id`, `permission_name`, `description`, `is_active`)
  SELECT m.`id`, s.`id`, ss.`id`, x.`perm`, x.`descr`, 1
  FROM `menus` m JOIN `submenus` s ON s.`menu_id` = m.`id` AND s.`submenu` = 'Sicksheet'
  JOIN `sub_submenus` ss ON ss.`submenu_id` = s.`id`
  JOIN (
    SELECT 'My Sick Sheets' AS `sub`, 'Request sick sheet' AS `perm`, 'Request a sick sheet form to attend treatment.' AS `descr`
    UNION ALL SELECT 'My Sick Sheets', 'View own sick sheets', 'View, track and print your own sick sheets.'
    UNION ALL SELECT 'My Sick Sheets', 'Upload sick sheet form', 'Upload the completed sick sheet form signed by the Medical Officer in Charge.'
    UNION ALL SELECT 'My Sick Sheets', 'Cancel sick sheet request', 'Withdraw your own sick sheet request before it is authorised.'
    UNION ALL SELECT 'Authorization', 'View sick sheet requests', 'View sick sheet requests waiting for authorisation.'
    UNION ALL SELECT 'Authorization', 'Authorize sick sheet', 'Authorise (sign) a sick sheet: it becomes valid for three months.'
    UNION ALL SELECT 'Authorization', 'Reject sick sheet', 'Reject a sick sheet request with a reason.'
    UNION ALL SELECT 'Excuse Duty', 'View returned sick sheet forms', 'View the completed sick sheet forms uploaded by employees.'
    UNION ALL SELECT 'Excuse Duty', 'Record excuse duty', 'Record the excuse duty / light duty granted and close the sick sheet.'
    UNION ALL SELECT 'Register', 'View sick sheet register', 'View every sick sheet with its status, dates and excuse duty.'
    UNION ALL SELECT 'Register', 'Export sick sheet register', 'Copy, download and print the sick sheet register.'
  ) x ON x.`sub` = ss.`sub_submenu`
  WHERE m.`menu` = 'Staff Permissions';

-- every employee may request, track, upload and cancel his/her own sick sheets: all active roles
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`, `is_active`)
  SELECT r.`id`, p.`id`, 1 FROM `roles` r JOIN `permissions` p
    ON p.`permission_name` IN ('Request sick sheet', 'View own sick sheets', 'Upload sick sheet form', 'Cancel sick sheet request')
  JOIN `menus` m ON m.`id` = p.`menu_id` AND m.`menu` = 'Staff Permissions'
  WHERE r.`is_active` = 1;
-- the Human Resource Officer handles the whole workflow
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`, `is_active`)
  SELECT r.`id`, p.`id`, 1 FROM `roles` r JOIN `permissions` p
  JOIN `menus` m ON m.`id` = p.`menu_id` AND m.`menu` = 'Staff Permissions'
  WHERE r.`role` = 'HRO';
