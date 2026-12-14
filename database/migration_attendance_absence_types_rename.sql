-- Attendance: the leave / absence types table is named att_absence_types. Run once, after migration_attendance_leave_types.sql
-- on a database that already has att_leave_types. The foreign key from att_leaves follows the rename.

RENAME TABLE att_leave_types TO att_absence_types;
