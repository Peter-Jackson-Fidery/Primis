-- PRIMIS: Swahili name of each section/unit (e.g. "Information and Communication Technology Unit" -> "Kitengo cha TEHAMA").
-- Optional (NULL until filled). Safe to run again.
ALTER TABLE departments ADD COLUMN IF NOT EXISTS swahili_name VARCHAR(255) NULL DEFAULT NULL AFTER name;
