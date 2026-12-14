-- Attendance: leave / absence types in their own table, and a proof document on each leave entered in Leaves & Absence.
-- att_leaves.leave_type keeps the type's name (attendance, sick sheets and reports read it) and is now tied to the new table.

CREATE TABLE IF NOT EXISTS att_leave_types (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(40) NOT NULL,
  proof_only TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = written only when the HRO accepts a sick sheet or emergency document, never typed into Leaves & Absence',
  sort_order INT NOT NULL DEFAULT 100,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_att_leave_type_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO att_leave_types (name, proof_only, sort_order) VALUES
  ('Annual leave', 0, 10),
  ('Sick leave', 1, 20),
  ('Excused sick day', 1, 30),
  ('Maternity / Paternity leave', 0, 40),
  ('Compassionate leave', 0, 50),
  ('Official duty', 0, 60),
  ('Other', 0, 80);

-- any older value not in the list above stays valid
INSERT IGNORE INTO att_leave_types (name, sort_order) SELECT DISTINCT leave_type, 90 FROM att_leaves;

ALTER TABLE att_leaves
  ADD COLUMN proof_name VARCHAR(250) NULL AFTER remarks,
  ADD COLUMN proof_stored VARCHAR(60) NULL AFTER proof_name,
  ADD COLUMN proof_mime VARCHAR(60) NULL AFTER proof_stored,
  ADD COLUMN proof_size INT UNSIGNED NULL AFTER proof_mime,
  ADD COLUMN proof_by BIGINT UNSIGNED NULL AFTER proof_size,
  ADD COLUMN proof_at DATETIME NULL AFTER proof_by,
  ADD CONSTRAINT fk_att_leave_type FOREIGN KEY (leave_type) REFERENCES att_leave_types (name) ON UPDATE CASCADE,
  ADD CONSTRAINT fk_att_leave_proof_by FOREIGN KEY (proof_by) REFERENCES users (id) ON DELETE SET NULL ON UPDATE CASCADE;
