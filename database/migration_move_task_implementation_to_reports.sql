-- PRIMIS migration (2026-10-28): the implementation report text and % live only in tasksmis_implementation_reports.
-- tasksmis_tasks.implementation / imp_percentage were a second copy that nothing reads. Earlier (imported) tasks
-- that reached Under Payment kept their text and % only there, so they first become Approved implementation reports.
-- Run once. Back up tasksmis_tasks first if you need the old values of tasks that had not reached Under Payment.

-- 1. one Approved report per task code that reached Under Payment (request_status >= 8), has text, and has no report yet
INSERT INTO `tasksmis_implementation_reports` (`task_code`, `implementation_report`, `percentage`, `status_id`, `created_by`, `updated_by`, `created_at`, `updated_at`)
SELECT t.`task_code`, MAX(t.`implementation`), MAX(t.`imp_percentage`),
       (SELECT s.`id` FROM `tasksmis_imp_statuses` s WHERE s.`status` = 'Approved' LIMIT 1),
       NULL, NULL, MIN(t.`created_at`), NOW()
FROM `tasksmis_tasks` t
LEFT JOIN `tasksmis_implementation_reports` r ON r.`task_code` = t.`task_code`
WHERE r.`id` IS NULL AND t.`request_status` >= 8 AND TRIM(COALESCE(t.`implementation`, '')) <> ''
GROUP BY t.`task_code`;

-- 2. history entry on each imported report (reports without any history are the ones just created)
INSERT INTO `tasksmis_implementation_comments` (`report_id`, `commented_by`, `action`, `comment`)
SELECT r.`id`, NULL, 'Imported', 'Imported as Approved from the earlier implementation data of the task.'
FROM `tasksmis_implementation_reports` r
WHERE r.`created_by` IS NULL AND r.`updated_by` IS NULL
  AND NOT EXISTS (SELECT 1 FROM `tasksmis_implementation_comments` c WHERE c.`report_id` = r.`id`);

-- 3. remove the duplicate columns
ALTER TABLE `tasksmis_tasks` DROP COLUMN `implementation`, DROP COLUMN `imp_percentage`;
