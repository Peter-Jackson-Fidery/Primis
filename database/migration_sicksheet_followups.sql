-- PRIMIS migration (2026-10-30): follow-up visits need their own proof.
-- The date the Medical Officer asked the employee to come back is only PLANNED: nothing goes to Attendance. After the visit the
-- employee uploads the proof; the HRO accepts it (that day becomes Sick leave) or not (the day stays absent). No proof, no Sick leave.
-- Safe to run more than once.
CREATE TABLE IF NOT EXISTS `sp_sicksheet_followups` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `sicksheet_id` bigint(20) UNSIGNED NOT NULL,
  `visit_date` date NOT NULL COMMENT 'the day the Medical Officer asked the employee to come back',
  `status` enum('Planned','Proof submitted','Accepted','Not accepted') NOT NULL DEFAULT 'Planned',
  `attempts` tinyint(3) UNSIGNED NOT NULL DEFAULT 0 COMMENT 'proofs uploaded so far',
  `original_name` varchar(255) DEFAULT NULL,
  `stored_name` varchar(80) DEFAULT NULL,
  `mime_type` varchar(100) DEFAULT NULL,
  `file_size` int(10) UNSIGNED DEFAULT NULL,
  `uploaded_by` bigint(20) UNSIGNED DEFAULT NULL,
  `uploaded_at` datetime DEFAULT NULL,
  `decided_by` bigint(20) UNSIGNED DEFAULT NULL,
  `decided_at` datetime DEFAULT NULL,
  `decision_note` varchar(500) DEFAULT NULL,
  `att_leave_id` bigint(20) UNSIGNED DEFAULT NULL COMMENT 'Sick leave written when the proof is accepted',
  `created_by` bigint(20) UNSIGNED DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sp_followup_day` (`sicksheet_id`, `visit_date`),
  KEY `idx_sp_followup_status` (`status`),
  CONSTRAINT `fk_sp_followup_sheet` FOREIGN KEY (`sicksheet_id`) REFERENCES `sp_sicksheets` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sp_followup_upload` FOREIGN KEY (`uploaded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_sp_followup_decided` FOREIGN KEY (`decided_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_sp_followup_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_sp_followup_leave` FOREIGN KEY (`att_leave_id`) REFERENCES `att_leaves` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
