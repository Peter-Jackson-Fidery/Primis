-- Sick sheets: the date the employee was seen at the health facility, as written on the returned form.
-- Recorded with the excuse duty; it confirms (or moves) the Sick leave of the day of treatment in Attendance.
ALTER TABLE sp_sicksheets
    ADD COLUMN seen_date DATE NULL AFTER form_returned_at;
