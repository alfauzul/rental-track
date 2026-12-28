-- update-112 (28 Dec 2026): the months between quarterly PMs can be changed in Settings > Service (zul).
-- Run in phpMyAdmin on the rentaltrack database. Safe to run again: it replaces a view and adds one setting
-- (3 months, as now) if it is not there yet. No records are changed.
INSERT IGNORE INTO app_settings (name, value, updated_by) VALUES ('pm_months', '3', 'update-112');
CREATE OR REPLACE VIEW machine_service_due AS
SELECT m.id AS machine_id, m.unit_id,
  lp.report_no AS last_pm_report,
  DATE(lp.report_date) AS last_pm_date,
  DATE(DATE_ADD(lp.report_date, INTERVAL pm.months MONTH)) AS next_pm_due,
  m.current_hourmeter - lp.hourmeter AS hours_since_pm,
  (DATE(DATE_ADD(lp.report_date, INTERVAL pm.months MONTH)) < CURRENT_DATE) AS overdue,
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
CROSS JOIN (SELECT COALESCE(NULLIF(MAX(CAST(value AS UNSIGNED)), 0), 3) AS months FROM app_settings WHERE name = 'pm_months') pm
WHERE m.ownership = 'own_fleet';
