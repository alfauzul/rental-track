-- update-66-machine-category (23 Dec 2026): machine category in Fleet, e.g. ScissorElectric19, ArticulatingDiesel60 (zul).
-- Run once in phpMyAdmin on the rentaltrack database, before uploading the zip.
-- Adds four columns, then fills them in for machines whose model is known. No existing data is changed.
ALTER TABLE machines
  ADD COLUMN boom_style ENUM('telescopic','articulating') NULL AFTER boom_type,
  ADD COLUMN power ENUM('electric','diesel') NULL AFTER boom_style,
  ADD COLUMN platform_height SMALLINT UNSIGNED NULL AFTER power,
  ADD COLUMN category VARCHAR(60) NULL AFTER platform_height,
  ADD KEY machines_category (category);

-- Scissor lifts
UPDATE machines SET power = 'electric', platform_height = 19 WHERE machine_type = 'scissor_lift' AND model IN ('GS-1930', 'GS-1932m', 'JLG-1930 ES', 'ZS0607HD');
UPDATE machines SET power = 'electric', platform_height = 20 WHERE machine_type = 'scissor_lift' AND model IN ('GS-2032', 'JLG-2032 ES');
UPDATE machines SET power = 'electric', platform_height = 26 WHERE machine_type = 'scissor_lift' AND model IN ('GS-2632', 'GS-2646');
UPDATE machines SET power = 'electric', platform_height = 32 WHERE machine_type = 'scissor_lift' AND model IN ('GS-3246', 'JLG-3246 ES', 'JLG-ES3246');
UPDATE machines SET power = 'electric', platform_height = 40 WHERE machine_type = 'scissor_lift' AND model IN ('GS-4047', 'GS-4046 E-Drive', 'JLG-4045 R');
UPDATE machines SET power = 'diesel', platform_height = 53 WHERE machine_type = 'scissor_lift' AND model = 'GS-5390';

-- Telescopic booms
UPDATE machines SET boom_style = 'telescopic', power = 'diesel', platform_height = 60 WHERE machine_type = 'boom_lift' AND model = '18RSJ';
UPDATE machines SET boom_style = 'telescopic', power = 'diesel', platform_height = 65 WHERE machine_type = 'boom_lift' AND model = 'S-65';
UPDATE machines SET boom_style = 'telescopic', power = 'diesel', platform_height = 85 WHERE machine_type = 'boom_lift' AND model IN ('S-85', '860SJ');
UPDATE machines SET boom_style = 'telescopic', power = 'diesel', platform_height = 120 WHERE machine_type = 'boom_lift' AND model = 'S-125';

-- Articulating booms
UPDATE machines SET boom_style = 'articulating', power = 'electric', platform_height = 30 WHERE machine_type = 'boom_lift' AND model IN ('Z-30/20N', 'Z-34/22N', 'Z-34/22 DC');
UPDATE machines SET boom_style = 'articulating', power = 'electric', platform_height = 45 WHERE machine_type = 'boom_lift' AND model IN ('Z-45/25J DC', 'E450AJ', 'JLG-E450AJ');
UPDATE machines SET boom_style = 'articulating', power = 'electric', platform_height = 60 WHERE machine_type = 'boom_lift' AND model = 'Z-60 DC';
UPDATE machines SET boom_style = 'articulating', power = 'diesel', platform_height = 45 WHERE machine_type = 'boom_lift' AND model IN ('Z-45/25J RT', 'ZA14J');
UPDATE machines SET boom_style = 'articulating', power = 'diesel', platform_height = 60 WHERE machine_type = 'boom_lift' AND model IN ('Z-60/34', 'Z-62/40', 'JLG 600AJ', 'ZA20J');
UPDATE machines SET boom_style = 'articulating', power = 'diesel', platform_height = 80 WHERE machine_type = 'boom_lift' AND model = 'Z-80/60';

-- AWP (mast lifts)
UPDATE machines SET power = 'electric', platform_height = 30 WHERE machine_type = 'awp' AND model IN ('JLG-AM30', '30AM', 'AWP-30S AC');
UPDATE machines SET power = 'electric', platform_height = 40 WHERE machine_type = 'awp' AND model IN ('AWP-40S', '41AM');

-- The category name, made the same way as in the app
UPDATE machines SET category = CONCAT(
    CASE machine_type WHEN 'scissor_lift' THEN 'Scissor' WHEN 'awp' THEN 'AWP' ELSE IF(boom_style = 'telescopic', 'Telescopic', 'Articulating') END,
    IF(power = 'electric', 'Electric', 'Diesel'), platform_height)
  WHERE power IS NOT NULL AND platform_height IS NOT NULL AND machine_type <> 'other';

-- Shows the machines still without a category: set these in Fleet > machine > Edit.
SELECT unit_id, model, machine_type, ownership FROM machines WHERE category IS NULL AND hidden = 0 ORDER BY ownership, unit_id;
