-- update-116 (28 Dec 2026, replaces update-115): depots MMHE, Bukit Kemuning and I-Parc, and each own fleet machine's depot from its last DEMOB (zul).
-- Run in phpMyAdmin on the rentaltrack database, before extracting the zip. Until now every machine had
-- "Bukit Kemuning", filled in by the import. This puts in the depot written on the machine's last DEMOB or location
-- transfer (Glide "Demob Site"); a machine whose last DEMOB has no depot becomes "Not set".
-- Cross rent machines have no depot. Fine to run whether or not the SQL of update-115 has run.
-- Safe to run again: the setting depots_loaded makes the second run change nothing.
SET @first = (SELECT COUNT(*) = 0 FROM app_settings WHERE name = 'depots_loaded');
UPDATE depots SET name = 'I-Parc' WHERE name = 'i-Parc' AND @first;
INSERT IGNORE INTO depots (name) SELECT n FROM (SELECT 'MMHE' AS n UNION ALL SELECT 'Bukit Kemuning' UNION ALL SELECT 'I-Parc') x WHERE @first;
UPDATE machines m
LEFT JOIN (
  SELECT machine_id, to_location FROM (
    SELECT machine_id, to_location, ROW_NUMBER() OVER (PARTITION BY machine_id ORDER BY COALESCE(done_at, planned_date) DESC, id DESC) AS rn
    FROM movements WHERE status = 'done' AND deleted_at IS NULL AND kind IN ('demob', 'location_transfer')
  ) x WHERE rn = 1
) lm ON lm.machine_id = m.id
LEFT JOIN depots d ON d.name = SUBSTRING_INDEX(lm.to_location, ' > ', -1)
SET m.depot_id = d.id
WHERE @first AND m.ownership = 'own_fleet';
UPDATE machines SET depot_id = NULL WHERE ownership <> 'own_fleet';
INSERT IGNORE INTO app_settings (name, value, updated_by) VALUES ('depots_loaded', '1', 'update-116');
SELECT COALESCE(d.name, 'Not set') AS depot, COUNT(*) AS own_fleet_machines
FROM machines m LEFT JOIN depots d ON d.id = m.depot_id WHERE m.hidden = 0 AND m.ownership = 'own_fleet' GROUP BY 1 ORDER BY 1;
