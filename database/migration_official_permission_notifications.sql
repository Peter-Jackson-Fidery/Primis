-- PRIMIS Staff Permissions > Official Permission: e-mail and SMS notifications (includes/official_permission_mail.php).
--   sent (or sent again after corrections) -> the approver (HoS/HoU of the section, or the RAS for a head's own request)
--   returned for corrections / approved / not approved / report accepted / report returned -> the employee
--   report attached -> the approver who decided; request cancelled while waiting -> that approver
-- The SMS follows the e-mail (same person, same moment). Each is recorded, sent after the page has been delivered,
-- never sent twice, and retried by the scheduled task. Safe to run again.

CREATE TABLE IF NOT EXISTS sp_official_permission_emails (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  permission_id bigint(20) unsigned NOT NULL,
  event_type varchar(30) NOT NULL COMMENT 'sent, returned, decided, report_attached, report_checked, cancelled',
  recipient_role varchar(40) NOT NULL,
  recipient_name varchar(180) DEFAULT NULL,
  recipient_email varchar(180) NOT NULL,
  subject varchar(255) NOT NULL,
  body_html mediumtext NOT NULL,
  body_text mediumtext NOT NULL,
  dedupe_key char(40) NOT NULL COMMENT 'sha1(request|event|round|recipient): the same notification is never sent twice',
  status varchar(15) NOT NULL DEFAULT 'Pending' COMMENT 'Pending, Sending, Sent, Failed, Skipped',
  attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
  last_error varchar(255) DEFAULT NULL,
  created_at datetime NOT NULL DEFAULT current_timestamp(),
  sent_at datetime DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_op_email_dedupe (dedupe_key),
  KEY idx_op_email_permission (permission_id),
  KEY idx_op_email_status (status, attempts),
  CONSTRAINT fk_op_email_permission FOREIGN KEY (permission_id) REFERENCES sp_official_permissions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sp_official_permission_sms (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  permission_id bigint(20) unsigned NOT NULL,
  event_type varchar(30) NOT NULL,
  recipient_role varchar(40) NOT NULL,
  recipient_name varchar(180) DEFAULT NULL,
  recipient_phone varchar(20) NOT NULL,
  message varchar(400) NOT NULL,
  dedupe_key char(40) NOT NULL COMMENT 'from the matching e-mail: the same SMS is never sent twice',
  status varchar(15) NOT NULL DEFAULT 'Pending' COMMENT 'Pending, Sending, Sent, Failed, Skipped',
  attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
  last_error varchar(255) DEFAULT NULL,
  created_at datetime NOT NULL DEFAULT current_timestamp(),
  sent_at datetime DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_op_sms_dedupe (dedupe_key),
  KEY idx_op_sms_permission (permission_id),
  KEY idx_op_sms_status (status, attempts),
  CONSTRAINT fk_op_sms_permission FOREIGN KEY (permission_id) REFERENCES sp_official_permissions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
