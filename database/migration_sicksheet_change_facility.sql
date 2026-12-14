-- PRIMIS migration (2026-10-29): Sicksheet - change of health facility
-- An employee whose sick sheet is authorised but not yet used (no completed form uploaded) can ask for a sick sheet to a
-- different health facility. The new request points to the sheet it replaces (replaces_id) and goes to the HRO:
-- authorised -> the old sheet becomes Replaced (no longer valid); rejected -> the old sheet stays valid.
-- Safe to run more than once.

INSERT IGNORE INTO `sp_sicksheet_statuses` (`id`, `status`, `seen_by_role`, `description`) VALUES
(7, 'Replaced', 'Employee', 'Replaced by a sick sheet to another health facility (change of facility authorised by the HRO). No longer valid.');

ALTER TABLE `sp_sicksheets` ADD COLUMN IF NOT EXISTS `replaces_id` bigint(20) UNSIGNED NULL COMMENT 'change of facility: the authorised sheet this request replaces' AFTER `request_note`;
ALTER TABLE `sp_sicksheets` ADD KEY IF NOT EXISTS `idx_sp_sicksheet_replaces` (`replaces_id`);
ALTER TABLE `sp_sicksheets` ADD CONSTRAINT `fk_sp_sicksheet_replaces` FOREIGN KEY IF NOT EXISTS (`replaces_id`) REFERENCES `sp_sicksheets` (`id`) ON DELETE SET NULL;
