-- Staff Permissions > Sicksheet: e-mail notifications (includes/sicksheet_mail.php).
-- Every e-mail is recorded here (Pending / Sending / Sent / Failed / Skipped), like hd_ticket_emails for Help Desk.
CREATE TABLE IF NOT EXISTS `sp_sicksheet_emails` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sicksheet_id` bigint(20) unsigned NOT NULL,
  `event_type` varchar(30) NOT NULL COMMENT 'requested, change_requested, cancelled, authorized, rejected, form_returned, ed_recorded',
  `recipient_role` varchar(40) NOT NULL,
  `recipient_name` varchar(180) DEFAULT NULL,
  `recipient_email` varchar(180) NOT NULL,
  `subject` varchar(255) NOT NULL,
  `body_html` mediumtext NOT NULL,
  `body_text` mediumtext NOT NULL,
  `dedupe_key` char(40) NOT NULL COMMENT 'sha1(sheet|event|recipient): the same notification is never sent twice',
  `status` varchar(15) NOT NULL DEFAULT 'Pending' COMMENT 'Pending, Sending, Sent, Failed, Skipped',
  `attempts` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `last_error` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `sent_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ss_email_dedupe` (`dedupe_key`),
  KEY `idx_ss_email_sheet` (`sicksheet_id`,`event_type`),
  KEY `idx_ss_email_status` (`status`,`attempts`),
  CONSTRAINT `fk_ss_email_sheet` FOREIGN KEY (`sicksheet_id`) REFERENCES `sp_sicksheets` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
