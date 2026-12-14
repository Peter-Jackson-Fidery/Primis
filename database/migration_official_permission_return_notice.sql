-- Official Permission: keep why a request was returned after it is sent again, and tell the HoS/HoU when the RAS returned one they had recommended.

ALTER TABLE sp_official_permissions
  ADD COLUMN return_count SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER return_reason,
  ADD COLUMN last_return_stage ENUM('HoS/HoU','RAS') NULL AFTER return_count,
  ADD COLUMN last_return_reason VARCHAR(255) NULL AFTER last_return_stage,
  ADD COLUMN last_return_at DATETIME NULL AFTER last_return_reason,
  ADD COLUMN prev_hos_line VARCHAR(255) NULL AFTER last_return_at,
  ADD COLUMN hos_return_seen TINYINT(1) NOT NULL DEFAULT 1 AFTER prev_hos_line;
