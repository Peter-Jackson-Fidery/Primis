-- The authorising HRO's signature on the sick sheet: the sheet keeps its own copy (storage/sicksheet-forms/sig-*.png),
-- so a later change of signature never alters a form already signed. Older sheets print the officer's current signature.
ALTER TABLE sp_sicksheets ADD COLUMN authorized_signature VARCHAR(80) NULL AFTER authorized_at;
