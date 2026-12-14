-- Implementation report statuses in workflow order, like tasksmis_request_statuses:
--   1 Draft, 2 Under Review, 3 Reviewed . to forward, 4 Under Analysis, 5 Analyzed . to forward, 6 Pending Approval, 7 Approved
-- Old ids: 1 Draft, 2 Under Review, 3 Under Analysis, 4 Pending Approval, 5 Approved, 6 Reviewed . to forward, 7 Analyzed . to forward
-- Old -> new: 1->1, 2->2, 6->3, 3->4, 7->5, 4->6, 5->7. Reports are remapped too. Runs only once (does nothing on the new layout).
-- Goes together with the new IMP_ST_* constants in includes/functions.php: upload that file at the same time.
SET @old_layout := (SELECT COUNT(*) FROM tasksmis_imp_statuses WHERE id = 6 AND status LIKE 'Reviewed%');

START TRANSACTION;
UPDATE tasksmis_implementation_reports SET status_id = CASE status_id WHEN 6 THEN 3 WHEN 3 THEN 4 WHEN 7 THEN 5 WHEN 4 THEN 6 WHEN 5 THEN 7 ELSE status_id END
  WHERE @old_layout = 1;
UPDATE tasksmis_imp_statuses SET id = id + 100 WHERE @old_layout = 1;
UPDATE tasksmis_imp_statuses SET id = CASE id WHEN 101 THEN 1 WHEN 102 THEN 2 WHEN 106 THEN 3 WHEN 103 THEN 4 WHEN 107 THEN 5 WHEN 104 THEN 6 WHEN 105 THEN 7 ELSE id END
  WHERE @old_layout = 1;
COMMIT;
ALTER TABLE tasksmis_imp_statuses AUTO_INCREMENT = 8;
SELECT id, status, seen_by_role FROM tasksmis_imp_statuses ORDER BY id;
