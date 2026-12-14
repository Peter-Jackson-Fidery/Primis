-- The "Station" printed on forms such as the sick sheet: a short place name per work station (the full name does not fit
-- the form's dotted line). The Regional Commissioners Office keeps Kibaha, as printed before; the others take the place in their name.
ALTER TABLE work_stations ADD COLUMN station_name varchar(60) NULL AFTER swahili_name;

UPDATE work_stations SET station_name = CASE id
  WHEN 1 THEN 'Kibaha'
  WHEN 2 THEN 'Bagamoyo' WHEN 3 THEN 'Kibaha' WHEN 4 THEN 'Kibiti' WHEN 5 THEN 'Kisarawe' WHEN 6 THEN 'Mafia' WHEN 7 THEN 'Mkuranga' WHEN 8 THEN 'Rufiji'
  WHEN 9 THEN 'Bagamoyo' WHEN 10 THEN 'Chalinze' WHEN 11 THEN 'Kibaha' WHEN 12 THEN 'Kibaha' WHEN 13 THEN 'Kibiti' WHEN 14 THEN 'Kisarawe'
  WHEN 15 THEN 'Mafia' WHEN 16 THEN 'Mkuranga' WHEN 17 THEN 'Rufiji' END
  WHERE station_name IS NULL AND id BETWEEN 1 AND 17;
