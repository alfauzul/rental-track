-- update-73-mmhe-epass (23 Dec 2026): "Track MMHE e-Pass" tick and expiry date on a machine (zul).
-- Run once in phpMyAdmin on the rentaltrack database, before uploading the zip.
-- The old "MMHE e-pass" text is kept as it is; where it holds a date, the machine is ticked with that date.
ALTER TABLE machines
  ADD COLUMN mmhe_epass_tracked BOOLEAN NOT NULL DEFAULT FALSE AFTER mmhe_epass,
  ADD COLUMN mmhe_epass_expiry DATE NULL AFTER mmhe_epass_tracked;

UPDATE machines SET mmhe_epass_expiry = LEFT(TRIM(mmhe_epass), 10), mmhe_epass_tracked = 1
WHERE TRIM(mmhe_epass) REGEXP '^20[0-9]{2}-(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])( |$)';

-- Shows every machine that had something in the old field. A row with mmhe_epass_tracked = 0 was not a date:
-- set it by hand in Fleet > machine > Edit.
SELECT unit_id, mmhe_epass AS old_text, mmhe_epass_tracked, mmhe_epass_expiry FROM machines
WHERE TRIM(COALESCE(mmhe_epass, '')) <> '' ORDER BY mmhe_epass_tracked, mmhe_epass_expiry;
