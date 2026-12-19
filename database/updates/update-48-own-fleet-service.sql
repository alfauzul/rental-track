-- update-48 (19 Dec 2026): PM / service status is worked out for own fleet machines only.
-- Cross rent machines get no PM due, PM overdue or service flags anywhere in the app (zul).
-- Run once in phpMyAdmin on the rentaltrack database. Safe: replaces a view, no data changed.
CREATE OR REPLACE VIEW machine_service_due AS
SELECT m.id AS machine_id, m.unit_id,
  lp.report_no AS last_pm_report,
  DATE(lp.report_date) AS last_pm_date,
  DATE(DATE_ADD(lp.report_date, INTERVAL 3 MONTH)) AS next_pm_due,
  m.current_hourmeter - lp.hourmeter AS hours_since_pm,
  (DATE(DATE_ADD(lp.report_date, INTERVAL 3 MONTH)) < CURRENT_DATE) AS overdue,
  EXISTS (SELECT 1 FROM rental_jobs j WHERE j.machine_id = m.id AND j.deleted_at IS NULL
          AND j.status = 'confirmed' AND CURRENT_DATE BETWEEN j.start_date AND j.end_date) AS on_rent
FROM machines m
LEFT JOIN (
  SELECT machine_id, report_no, report_date, hourmeter FROM (
    SELECT r.*, ROW_NUMBER() OVER (PARTITION BY machine_id ORDER BY report_date DESC) AS rn
    FROM inspection_reports r
    WHERE r.deleted_at IS NULL AND r.status = 'completed' AND r.inspection_type REGEXP 'quarterly|semi-annually|annually'
  ) x WHERE rn = 1
) lp ON lp.machine_id = m.id
WHERE m.ownership = 'own_fleet';
