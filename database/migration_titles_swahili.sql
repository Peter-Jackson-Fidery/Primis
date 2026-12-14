-- PRIMIS: Swahili name of each title (e.g. "Regional Commissioner" -> "Mkuu wa Mkoa").
-- Optional (NULL until filled). Safe to run again.
ALTER TABLE titles ADD COLUMN IF NOT EXISTS swahili_title VARCHAR(180) NULL DEFAULT NULL AFTER title;
