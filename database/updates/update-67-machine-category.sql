-- update-67-machine-category (23 Dec 2026): machine category in Fleet, e.g. ScissorElectric19, ArticulatingDiesel60 (zul).
-- Replaces update-66, which was never installed. Run once in phpMyAdmin on the rentaltrack database, before uploading the zip.
-- Adds one column, then fills it in for machines whose model is known. No existing data is changed.
ALTER TABLE machines
  ADD COLUMN category VARCHAR(60) NULL AFTER boom_type,
  ADD KEY machines_category (category);

UPDATE machines SET category = CASE
    WHEN machine_type = 'scissor_lift' THEN CASE
      WHEN model IN ('GS-1930', 'GS-1932m', 'JLG-1930 ES', 'ZS0607HD') THEN 'ScissorElectric19'
      WHEN model IN ('GS-2032', 'JLG-2032 ES') THEN 'ScissorElectric20'
      WHEN model IN ('GS-2632', 'GS-2646') THEN 'ScissorElectric26'
      WHEN model IN ('GS-3246', 'JLG-3246 ES', 'JLG-ES3246') THEN 'ScissorElectric32'
      WHEN model IN ('GS-4047', 'GS-4046 E-Drive', 'JLG-4045 R') THEN 'ScissorElectric40'
      WHEN model = 'GS-5390' THEN 'ScissorDiesel53' END
    WHEN machine_type = 'boom_lift' THEN CASE
      WHEN model = '18RSJ' THEN 'TelescopicDiesel60'
      WHEN model = 'S-65' THEN 'TelescopicDiesel65'
      WHEN model IN ('S-85', '860SJ') THEN 'TelescopicDiesel85'
      WHEN model = 'S-125' THEN 'TelescopicDiesel120'
      WHEN model IN ('Z-30/20N', 'Z-34/22N', 'Z-34/22 DC') THEN 'ArticulatingElectric30'
      WHEN model IN ('Z-45/25J DC', 'E450AJ', 'JLG-E450AJ') THEN 'ArticulatingElectric45'
      WHEN model = 'Z-60 DC' THEN 'ArticulatingElectric60'
      WHEN model IN ('Z-45/25J RT', 'ZA14J') THEN 'ArticulatingDiesel45'
      WHEN model IN ('Z-60/34', 'Z-62/40', 'JLG 600AJ', 'ZA20J') THEN 'ArticulatingDiesel60'
      WHEN model = 'Z-80/60' THEN 'ArticulatingDiesel80' END
    WHEN machine_type = 'awp' THEN CASE
      WHEN model IN ('JLG-AM30', '30AM', 'AWP-30S AC') THEN 'AWPElectric30'
      WHEN model IN ('AWP-40S', '41AM') THEN 'AWPElectric40' END
  END;

-- Shows the active machines still without a category: set these in Fleet > machine > Edit.
SELECT unit_id, model, machine_type, ownership FROM machines WHERE category IS NULL AND hidden = 0 ORDER BY ownership, unit_id;
