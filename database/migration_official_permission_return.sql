-- Official Permission: the HoS/HoU or the RAS can return a request to the employee for corrections.

ALTER TABLE sp_official_permissions
  MODIFY status ENUM('Draft','With HoS/HoU','With RAS','Returned','Approved','Not approved','Cancelled') NOT NULL DEFAULT 'Draft',
  ADD COLUMN return_stage ENUM('HoS/HoU','RAS') NULL AFTER att_leave_id,
  ADD COLUMN return_reason VARCHAR(255) NULL AFTER return_stage;
