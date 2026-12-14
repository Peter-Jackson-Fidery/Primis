-- PRIMIS Attendance: office PC agent (agent/primis-agent.php).
-- The live server cannot reach the fingerprint devices on the office network, so a PC in the office (on 24/7, on the
-- same network as the devices) reads them and sends the punches to PRIMIS over HTTPS (public/api/attendance-agent.php).
-- Device actions started in PRIMIS (download punches now, test connection, send employees to the device) are queued
-- here and done by the agent the next time it checks in (every minute). Safe to run again.

CREATE TABLE IF NOT EXISTS att_agent_commands (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  device_id bigint(20) unsigned DEFAULT NULL COMMENT 'NULL = every active device',
  command varchar(20) NOT NULL COMMENT 'sync, test, push_users',
  payload mediumtext DEFAULT NULL COMMENT 'JSON: for push_users the employees (User ID + name) to send',
  status varchar(12) NOT NULL DEFAULT 'Pending' COMMENT 'Pending, Running, Done, Failed',
  result text DEFAULT NULL,
  requested_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL DEFAULT current_timestamp(),
  picked_at datetime DEFAULT NULL,
  done_at datetime DEFAULT NULL,
  PRIMARY KEY (id),
  KEY idx_att_agent_cmd_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS att_agent_status (
  id tinyint(3) unsigned NOT NULL,
  agent_name varchar(80) DEFAULT NULL,
  last_seen_at datetime DEFAULT NULL,
  last_ip varchar(45) DEFAULT NULL,
  version varchar(20) DEFAULT NULL,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
