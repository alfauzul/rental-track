-- Undo of update-151: only if you want the cleared machines back on the RI waiting list. Import in phpMyAdmin.
-- For one machine only, add at the end of the UPDATE:  AND machine_id = (SELECT id FROM machines WHERE unit_id = 'EB33-65D')
UPDATE movements SET ri_cleared_for = NULL WHERE ri_cleared_for IS NOT NULL;
SELECT COUNT(*) AS still_cleared FROM movements WHERE ri_cleared_for IS NOT NULL;
