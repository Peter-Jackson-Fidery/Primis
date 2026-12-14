-- Leaves & Absence types: "Permission" is removed (permission to be out of the office goes through Staff Permissions >
-- Official Permission, whose accepted report adds "Official permission" days to Attendance), and "Official duty / Training"
-- becomes "Official duty". Only when no leave uses them.
DELETE FROM att_absence_types
  WHERE name = 'Permission' AND proof_only = 0
    AND NOT EXISTS (SELECT 1 FROM att_leaves l WHERE l.leave_type = 'Permission');
UPDATE att_absence_types SET name = 'Official duty'
  WHERE name = 'Official duty / Training'
    AND NOT EXISTS (SELECT 1 FROM att_leaves l WHERE l.leave_type = 'Official duty / Training')
    AND NOT EXISTS (SELECT 1 FROM (SELECT name FROM att_absence_types) x WHERE x.name = 'Official duty');
