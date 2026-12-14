-- PRIMIS Tasks Management: e-mail milestones (fewer e-mails).
-- A milestone e-mail (e.g. "all OC cashflow of a department requested -> HoS/HoU", "all departments sent requests -> AAS PC")
-- is sent ONCE per month (and per department where it applies): its row here is written first, so it can never be sent twice.
-- A row 'ret_<stage>' marks requests/reports returned to that stage; when they are sent on again the next person gets one
-- "sent again after correction" e-mail and the mark is removed. Safe to run again.

CREATE TABLE IF NOT EXISTS tasksmis_email_milestones (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  kind varchar(10) NOT NULL COMMENT 'request or report',
  milestone varchar(30) NOT NULL COMMENT 'hos_ready, aas_ready, ras_ready, ca_ready, bo_approved, bo_paid, or ret_<stage> (returned, waiting to be sent again)',
  financial_year int(11) NOT NULL DEFAULT 0,
  month tinyint(3) unsigned NOT NULL,
  year smallint(5) unsigned NOT NULL,
  department bigint(20) unsigned NOT NULL DEFAULT 0 COMMENT '0 = the whole month (all departments)',
  created_at datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (id),
  UNIQUE KEY uq_tm_milestone (kind, milestone, financial_year, month, year, department)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
