-- update-151, file 2 of 2 (29 Dec 2026): one-time clear of old machines waiting for their receiving inspection (RI) (zul).
-- Run in phpMyAdmin on the rentaltrack database, BEFORE extracting the zip: the new file needs this column.
-- Marks the last DEMOB of each machine as "no RI needed" when that DEMOB was before 15 Dec 2026 and no RI is in progress.
-- Makes no RI reports and changes no other data. The date is fixed, so running it again later never reaches newer DEMOBs.
SET @have = (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'movements' AND column_name = 'ri_cleared_for');
SET @sql = IF(@have = 0, 'ALTER TABLE movements ADD COLUMN ri_cleared_for DATETIME NULL', 'SELECT 1');
PREPARE add_column FROM @sql;
EXECUTE add_column;
DEALLOCATE PREPARE add_column;

UPDATE movements v JOIN (
SELECT m.id AS machine_id, d.at
FROM machines m
JOIN (SELECT machine_id, MAX(done_at) AS at FROM movements WHERE kind = 'demob' AND status = 'done' AND deleted_at IS NULL GROUP BY machine_id) d ON d.machine_id = m.id
LEFT JOIN (SELECT machine_id, MAX(done_at) AS at FROM movements WHERE kind = 'mob' AND status = 'done' AND deleted_at IS NULL GROUP BY machine_id) o ON o.machine_id = m.id
LEFT JOIN (SELECT machine_id, MAX(report_date) AS at FROM inspection_reports WHERE kind = 'receiving' AND status = 'completed' AND deleted_at IS NULL GROUP BY machine_id) r ON r.machine_id = m.id
LEFT JOIN (SELECT machine_id, MAX(report_no) AS no FROM inspection_reports WHERE kind = 'receiving' AND status = 'draft' AND deleted_at IS NULL GROUP BY machine_id) w ON w.machine_id = m.id
WHERE m.ownership = 'own_fleet' AND m.hidden = 0 AND m.deleted_at IS NULL
  AND (o.at IS NULL OR o.at <= d.at)
  AND (r.at IS NULL OR DATE(r.at) < DATE(d.at))
  AND w.no IS NULL AND d.at < '2026-12-15'
) c ON c.machine_id = v.machine_id AND c.at = v.done_at
SET v.ri_cleared_for = v.done_at
WHERE v.kind = 'demob' AND v.status = 'done' AND v.deleted_at IS NULL;

SELECT m.unit_id AS cleared_machine, m.model, DATE_FORMAT(v.done_at, '%e %b %Y') AS last_demob
FROM movements v JOIN machines m ON m.id = v.machine_id
WHERE v.ri_cleared_for IS NOT NULL
ORDER BY m.unit_id
LIMIT 500;
