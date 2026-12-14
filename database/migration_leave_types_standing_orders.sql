-- Leave types of the Standing Orders of the Public Service, 2009, each with its Standing Order reference
-- (shown next to the name in Leaves & Absence). Names stay in the system's sentence case; "Sick leave" keeps its name
-- because the sick sheet writes it. "Maternity / Paternity leave" (never used) becomes two types.
ALTER TABLE att_absence_types ADD COLUMN so_reference VARCHAR(40) NULL AFTER name;

UPDATE att_absence_types SET name = 'Maternity leave' WHERE name = 'Maternity / Paternity leave'
  AND NOT EXISTS (SELECT 1 FROM att_leaves l WHERE l.leave_type = 'Maternity / Paternity leave');

INSERT IGNORE INTO att_absence_types (name, proof_only, sort_order) VALUES
  ('Leave pending completion of contract', 0, 20),
  ('Leave pending retirement', 0, 30),
  ('Paternity leave', 0, 50),
  ('Special leave of absence', 0, 60),
  ('Leave without pay', 0, 70),
  ('Sabbatical leave', 0, 80),
  ('Convalescent leave', 0, 100);

-- references and the order of the Standing Orders list; the others follow
UPDATE att_absence_types t JOIN (
    SELECT 'Annual leave' AS n, 'SO H.1, H.4, H.5' AS ref, 10 AS ord
    UNION ALL SELECT 'Leave pending completion of contract', 'SO H.7', 20
    UNION ALL SELECT 'Leave pending retirement', 'SO H.8', 30
    UNION ALL SELECT 'Maternity leave', 'SO H.12', 40
    UNION ALL SELECT 'Paternity leave', 'SO H.13', 50
    UNION ALL SELECT 'Special leave of absence', 'SO H.14', 60
    UNION ALL SELECT 'Leave without pay', 'SO H.19', 70
    UNION ALL SELECT 'Sabbatical leave', 'SO H.20', 80
    UNION ALL SELECT 'Sick leave', 'SO K.11', 90
    UNION ALL SELECT 'Excused sick day', NULL, 95
    UNION ALL SELECT 'Convalescent leave', NULL, 100
    UNION ALL SELECT 'Compassionate leave', NULL, 110
    UNION ALL SELECT 'Official duty', NULL, 120
    UNION ALL SELECT 'Official permission', NULL, 130
    UNION ALL SELECT 'Other', NULL, 200
  ) x ON x.n = t.name
  SET t.so_reference = x.ref, t.sort_order = x.ord;
