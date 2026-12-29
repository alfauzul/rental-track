-- update-151, file 1 of 2 (29 Dec 2026): shows what file 2 will do. CHANGES NOTHING. Import in phpMyAdmin.
-- Every machine now waiting for its receiving inspection (RI), and whether it will be cleared.
-- Cleared: last DEMOB before 15 Dec 2026 (more than 2 weeks before 29 Dec) and no RI in progress.
SELECT m.unit_id AS machine, m.model, DATE_FORMAT(d.at, '%e %b %Y') AS last_demob,
  CASE WHEN w.no IS NOT NULL THEN CONCAT('Stays: RI in progress, ', w.no)
       WHEN d.at >= '2026-12-15' THEN 'Stays: DEMOB in the last 2 weeks'
       ELSE 'WILL BE CLEARED' END AS what_happens
FROM machines m
JOIN (SELECT machine_id, MAX(done_at) AS at FROM movements WHERE kind = 'demob' AND status = 'done' AND deleted_at IS NULL GROUP BY machine_id) d ON d.machine_id = m.id
LEFT JOIN (SELECT machine_id, MAX(done_at) AS at FROM movements WHERE kind = 'mob' AND status = 'done' AND deleted_at IS NULL GROUP BY machine_id) o ON o.machine_id = m.id
LEFT JOIN (SELECT machine_id, MAX(report_date) AS at FROM inspection_reports WHERE kind = 'receiving' AND status = 'completed' AND deleted_at IS NULL GROUP BY machine_id) r ON r.machine_id = m.id
LEFT JOIN (SELECT machine_id, MAX(report_no) AS no FROM inspection_reports WHERE kind = 'receiving' AND status = 'draft' AND deleted_at IS NULL GROUP BY machine_id) w ON w.machine_id = m.id
WHERE m.ownership = 'own_fleet' AND m.hidden = 0 AND m.deleted_at IS NULL
  AND (o.at IS NULL OR o.at <= d.at)
  AND (r.at IS NULL OR DATE(r.at) < DATE(d.at))
ORDER BY (w.no IS NULL AND d.at < '2026-12-15') DESC, m.unit_id
LIMIT 500;
