-- PRIMIS Tasks Management: e-mail notifications (fund requests and implementation reports).
-- Every e-mail is recorded here and sent after the page has been delivered (includes/tasks_mail.php).
-- One e-mail per action and per recipient: a bulk action on 50 requests sends each next person ONE e-mail listing them.
-- Failed or skipped e-mails are retried by the scheduled task (tasks/auto-close-resolved.php). Safe to run again.

CREATE TABLE IF NOT EXISTS tasksmis_emails (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  kind varchar(10) NOT NULL COMMENT 'request or report',
  event_type varchar(40) NOT NULL COMMENT 'submitted, forwarded, returned, approved, under_payment, paid, ...',
  task_codes text NOT NULL COMMENT 'the task codes this e-mail lists (comma separated)',
  recipient_role varchar(40) NOT NULL,
  recipient_name varchar(180) DEFAULT NULL,
  recipient_email varchar(180) NOT NULL,
  subject varchar(255) NOT NULL,
  body_html mediumtext NOT NULL,
  body_text mediumtext NOT NULL,
  dedupe_key char(40) NOT NULL COMMENT 'sha1(action|recipient): the same notification is never sent twice',
  status varchar(15) NOT NULL DEFAULT 'Pending' COMMENT 'Pending, Sending, Sent, Failed, Skipped',
  attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
  last_error varchar(255) DEFAULT NULL,
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL DEFAULT current_timestamp(),
  sent_at datetime DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tm_email_dedupe (dedupe_key),
  KEY idx_tm_email_status (status, attempts),
  KEY idx_tm_email_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
