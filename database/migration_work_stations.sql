-- Work stations, as in the rsms database (table work_stations, same ids, English and Swahili names), and each employee's
-- work station (employees.work_station, like title / department / office_location). Every existing employee is at the
-- Regional Commissioners Office - Pwani (station 1); change individuals in Settings > Employees.
CREATE TABLE IF NOT EXISTS work_stations (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(150) NOT NULL,
  swahili_name varchar(150) DEFAULT NULL,
  is_active tinyint(1) NOT NULL DEFAULT 1,
  created_at timestamp NOT NULL DEFAULT current_timestamp(),
  updated_at timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (id),
  UNIQUE KEY uq_work_station_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO work_stations (id, name, swahili_name) VALUES
  (1, 'Regional Commissioners Office - Pwani', 'Ofisi ya Mkuu wa Mkoa wa Pwani'),
  (2, 'District Commissioners Office - Bagamoyo', 'Ofisi ya Mkuu wa Wilaya - Bagamoyo'),
  (3, 'District Commissioners Office - Kibaha', 'Ofisi ya Mkuu wa Wilaya - Kibaha'),
  (4, 'District Commissioners Office - Kibiti', 'Ofisi ya Mkuu wa Wilaya - Kibiti'),
  (5, 'District Commissioners Office - Kisarawe', 'Ofisi ya Mkuu wa Wilaya - Kisarawe'),
  (6, 'District Commissioners Office - Mafia', 'Ofisi ya Mkuu wa Wilaya - Mafia'),
  (7, 'District Commissioners Office - Mkuranga', 'Ofisi ya Mkuu wa Wilaya - Mkuranga'),
  (8, 'District Commissioners Office - Rufiji', 'Ofisi ya Mkuu wa Wilaya - Rufiji'),
  (9, 'Bagamoyo District Council', 'Halmashauri ya Wilaya - Bagamoyo'),
  (10, 'Chalinze District Council', 'Halmashauri ya Wilaya - Chalinze'),
  (11, 'Kibaha District Council', 'Halmashauri ya Wilaya - Kibaha'),
  (12, 'Kibaha Town Council', 'Halmashauri ya Mji - Kibaha'),
  (13, 'Kibiti District Council', 'Halmashauri ya Wilaya - Kibiti'),
  (14, 'Kisarawe District Council', 'Halmashauri ya Wilaya - Kisarawe'),
  (15, 'Mafia District Council', 'Halmashauri ya Wilaya - Mafia'),
  (16, 'Mkuranga District Council', 'Halmashauri ya Wilaya - Mkuranga'),
  (17, 'Rufiji District Council', 'Halmashauri ya Wilaya - Rufiji');

ALTER TABLE employees ADD COLUMN work_station bigint(20) unsigned NULL AFTER department,
  ADD KEY idx_employee_work_station (work_station),
  ADD CONSTRAINT fk_employee_work_station FOREIGN KEY (work_station) REFERENCES work_stations (id) ON UPDATE CASCADE;

UPDATE employees SET work_station = 1 WHERE work_station IS NULL;
