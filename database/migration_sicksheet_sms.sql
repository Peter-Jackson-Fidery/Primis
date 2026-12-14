-- PRIMIS Staff Permissions > Sicksheet and Emergency Treatment: SMS notifications.
-- The SMS follows the e-mail: whoever is e-mailed about a sick sheet / emergency report also gets a short SMS at the same
-- moment. Every SMS is recorded here, sent after the
-- page has been delivered, and retried by the scheduled task. Safe to run again.

CREATE TABLE IF NOT EXISTS sp_sicksheet_sms (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  sicksheet_id bigint(20) unsigned DEFAULT NULL,
  emergency_id bigint(20) unsigned DEFAULT NULL,
  event_type varchar(40) NOT NULL,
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
  UNIQUE KEY uq_ss_sms_dedupe (dedupe_key),
  KEY idx_ss_sms_status (status, attempts),
  KEY idx_ss_sms_sheet (sicksheet_id),
  KEY idx_ss_sms_emergency (emergency_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
