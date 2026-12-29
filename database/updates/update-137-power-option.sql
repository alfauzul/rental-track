-- update-137 (29 Dec 2026): Boom type (IC / DC) becomes Power option (DC / RT) (zul).
-- Run in phpMyAdmin on the rentaltrack database, BEFORE extracting the zip.
-- Changes IC to RT on machines and on service reports. DC and empty ones stay as they are. Safe to run again.
UPDATE machines SET boom_type = 'RT' WHERE TRIM(boom_type) = 'IC';
UPDATE machines SET boom_type = 'DC' WHERE TRIM(boom_type) = 'DC';
UPDATE inspection_reports SET boom_type = 'RT' WHERE TRIM(boom_type) = 'IC';

-- To check: no IC left in either list.
SELECT 'machines' AS list, COALESCE(boom_type, 'not set') AS power_option, COUNT(*) AS total FROM machines GROUP BY boom_type
UNION ALL
SELECT 'service reports', COALESCE(boom_type, 'not set'), COUNT(*) FROM inspection_reports GROUP BY boom_type;
