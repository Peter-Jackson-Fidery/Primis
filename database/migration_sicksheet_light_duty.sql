-- PRIMIS migration (2026-10-29): light duty reaches the head of section.
-- Light duty = the employee comes to work but only for lighter tasks for some days. The head of section gives out the work, so
-- he/she must know: the doctor's restriction is recorded, the head of section sees his/her staff on light / excuse duty on the
-- new page Staff Permissions > Sicksheet > Section Duty (and on the bell) and confirms the light duty; e-mail as well.
-- Safe to run more than once.

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sp_sicksheets' AND COLUMN_NAME = 'ed_restriction');
SET @s := IF(@c = 0, "ALTER TABLE `sp_sicksheets`
    ADD COLUMN `ed_restriction` varchar(500) DEFAULT NULL COMMENT 'light duty: what the employee must not do, as written by the Medical Officer' AFTER `ed_end`,
    ADD COLUMN `head_ack_by` bigint(20) UNSIGNED DEFAULT NULL COMMENT 'head of section who confirmed the light duty' AFTER `ed_recorded_at`,
    ADD COLUMN `head_ack_at` datetime DEFAULT NULL AFTER `head_ack_by`,
    ADD CONSTRAINT `fk_sp_sicksheet_head_ack` FOREIGN KEY (`head_ack_by`) REFERENCES `users` (`id`) ON DELETE SET NULL", 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- menu: Staff Permissions > Sicksheet > Section Duty (after Emergency Treatment, before Register)
UPDATE `sub_submenus` ss JOIN `submenus` s ON s.`id` = ss.`submenu_id` AND s.`submenu` = 'Sicksheet'
  SET ss.`sort_order` = 6 WHERE ss.`sub_submenu` = 'Register';
INSERT IGNORE INTO `sub_submenus` (`submenu_id`, `sub_submenu`, `sort_order`, `is_active`)
  SELECT s.`id`, 'Section Duty', 5, 1 FROM `submenus` s JOIN `menus` m ON m.`id` = s.`menu_id` AND m.`menu` = 'Staff Permissions'
  WHERE s.`submenu` = 'Sicksheet';

INSERT IGNORE INTO `permissions` (`menu_id`, `submenu_id`, `sub_submenu_id`, `permission_name`, `description`, `is_active`)
  SELECT m.`id`, s.`id`, ss.`id`, 'View section light duty', 'See the staff of your section on light duty or excuse duty, with the doctor''s restriction, and confirm the light duty.', 1
  FROM `menus` m JOIN `submenus` s ON s.`menu_id` = m.`id` AND s.`submenu` = 'Sicksheet'
  JOIN `sub_submenus` ss ON ss.`submenu_id` = s.`id` AND ss.`sub_submenu` = 'Section Duty'
  WHERE m.`menu` = 'Staff Permissions';

-- heads of section / unit (their own section) and the HRO (all sections)
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`, `is_active`)
  SELECT r.`id`, p.`id`, 1 FROM `roles` r JOIN `permissions` p ON p.`permission_name` = 'View section light duty'
  WHERE r.`role` IN ('HoS/HoU', 'HRO')
    AND NOT EXISTS (SELECT 1 FROM `role_permissions` x WHERE x.`role_id` = r.`id` AND x.`permission_id` = p.`id`);
