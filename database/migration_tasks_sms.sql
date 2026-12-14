-- PRIMIS Tasks Management: SMS notifications. The SMS follows the e-mail: whoever is e-mailed about a fund request or
-- implementation report (milestone, return, "sent again") also gets a short SMS at the same moment, and nobody else.
-- Every SMS is recorded here, sent after the page has been delivered, and retried by the scheduled task. Safe to run again.

CREATE TABLE IF NOT EXISTS tasksmis_sms (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  kind varchar(10) NOT NULL COMMENT 'request or report',
  event_type varchar(40) NOT NULL COMMENT 'milestone, deadline, returned, resent',
  task_codes text NOT NULL COMMENT 'the task codes the matching e-mail lists (comma separated)',
  recipient_role varchar(40) NOT NULL,
  recipient_name varchar(180) DEFAULT NULL,
  recipient_phone varchar(20) NOT NULL,
  message varchar(400) NOT NULL,
  dedupe_key char(40) NOT NULL COMMENT 'sha1(action|phone): the same SMS is never sent twice',
  status varchar(15) NOT NULL DEFAULT 'Pending' COMMENT 'Pending, Sending, Sent, Failed, Skipped',
  attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
  last_error varchar(255) DEFAULT NULL,
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL DEFAULT current_timestamp(),
  sent_at datetime DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tm_sms_dedupe (dedupe_key),
  KEY idx_tm_sms_status (status, attempts),
  KEY idx_tm_sms_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
