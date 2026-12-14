-- PRIMIS migration (2026-10-28): one implementation status only.
-- The implementation report's status lives in tasksmis_implementation_reports.status_id.
-- tasksmis_tasks.implementation_status was a second copy that could disagree with it, so it is removed.
ALTER TABLE `tasksmis_tasks` DROP FOREIGN KEY `fk_tasksmis_tasks_implementation_status`;
ALTER TABLE `tasksmis_tasks` DROP INDEX `idx_tasksmis_tasks_implementation_status`;
ALTER TABLE `tasksmis_tasks` DROP COLUMN `implementation_status`;
