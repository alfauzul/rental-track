-- update-51: these machines are partner / client machines that the Glide data marked as own fleet.
-- Mark them Cross rent, so Analysis (and the Home / Fleet own fleet counts and PM monitoring) leave them out.
UPDATE machines SET ownership = 'cross_rent'
WHERE ownership = 'own_fleet'
  AND unit_id IN ('ETHOZ-600AJ-01', 'MANITOU-100VJR-01', 'BES-04-', 'G-FORCE-Z-34/22DC-01', 'Client''s Machine');
-- Check: lists any own fleet machine left whose ID is not in the Equip-Inc style (EB.., ES.., EA..).
SELECT unit_id, model FROM machines WHERE ownership = 'own_fleet' AND hidden = 0 AND unit_id NOT REGEXP '^E[A-Z][0-9]+-';
