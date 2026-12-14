-- PRIMIS: att_absence_types renumbered 1..15 with no gaps, in Standing Order order (H.1 ... H.20, K.11),
-- then the types without an SO reference, and "Other" always last. sort_order follows the same order (id x 10).
-- Safe: att_leaves.leave_type refers to the NAME (fk_att_leave_type -> att_absence_types.name), and the code looks types up by name.
-- Matching is by name, so it is safe to run again.

START TRANSACTION;
UPDATE att_absence_types SET id = id + 1000;
UPDATE att_absence_types SET id = 1,  sort_order = 10  WHERE name = 'Annual leave';                          -- SO H.1, H.4, H.5
UPDATE att_absence_types SET id = 2,  sort_order = 20  WHERE name = 'Leave pending completion of contract';  -- SO H.7
UPDATE att_absence_types SET id = 3,  sort_order = 30  WHERE name = 'Leave pending retirement';              -- SO H.8
UPDATE att_absence_types SET id = 4,  sort_order = 40  WHERE name = 'Maternity leave';                       -- SO H.12
UPDATE att_absence_types SET id = 5,  sort_order = 50  WHERE name = 'Paternity leave';                       -- SO H.13
UPDATE att_absence_types SET id = 6,  sort_order = 60  WHERE name = 'Special leave of absence';              -- SO H.14
UPDATE att_absence_types SET id = 7,  sort_order = 70  WHERE name = 'Leave without pay';                     -- SO H.19
UPDATE att_absence_types SET id = 8,  sort_order = 80  WHERE name = 'Sabbatical leave';                      -- SO H.20
UPDATE att_absence_types SET id = 9,  sort_order = 90  WHERE name = 'Sick leave';                            -- SO K.11
UPDATE att_absence_types SET id = 10, sort_order = 100 WHERE name = 'Excused sick day';
UPDATE att_absence_types SET id = 11, sort_order = 110 WHERE name = 'Convalescent leave';
UPDATE att_absence_types SET id = 12, sort_order = 120 WHERE name = 'Compassionate leave';
UPDATE att_absence_types SET id = 13, sort_order = 130 WHERE name = 'Official duty';
UPDATE att_absence_types SET id = 14, sort_order = 140 WHERE name = 'Official permission';
UPDATE att_absence_types SET id = 15, sort_order = 999 WHERE name = 'Other';                                 -- always last
-- any type not listed above (added later by hand) keeps its place after these, before "Other" is unaffected
SET @n := 15;
UPDATE att_absence_types SET id = (@n := @n + 1), sort_order = 150 + @n WHERE id > 1000 ORDER BY sort_order, name;
COMMIT;
ALTER TABLE att_absence_types AUTO_INCREMENT = 1;

SELECT id, name, so_reference, proof_only, sort_order, is_active FROM att_absence_types ORDER BY id;
