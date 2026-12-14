DELIMITER $$
CREATE TRIGGER trg_tasksmis_tasks_deadline_bi BEFORE INSERT ON `tasksmis_tasks` FOR EACH ROW BEGIN
  DECLARE dl DATETIME;
  SELECT task_deadline INTO dl FROM tasksmis_month WHERE `month` = NEW.`month` AND `year` = NEW.`year` ORDER BY id DESC LIMIT 1;
  IF dl IS NULL OR CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '+03:00') >= dl THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The deadline for creating tasks for this task month and year has passed (or is not configured).';
  END IF;
END$$
DELIMITER ;
