-- update-86-workshop-attendance (24 Dec 2026): a workshop task takes several attendances until it is done (zul).
-- Run ONCE in phpMyAdmin on the rentaltrack database, BEFORE extracting the zip. Needs update-77.

SET NAMES utf8mb4;

-- service_visits now holds service call visits (call_id) and workshop task attendances (task_id).
ALTER TABLE service_visits
  MODIFY call_id BIGINT UNSIGNED NULL,
  ADD COLUMN task_id BIGINT UNSIGNED AFTER call_id,
  ADD KEY service_visits_task (task_id, visited_at),
  ADD CONSTRAINT service_visits_task_fk FOREIGN KEY (task_id) REFERENCES service_tasks (id);

-- Tasks marked done since update-77 already put activities on timesheets: that becomes their first attendance,
-- and the activities now belong to it, so nothing is added twice.
INSERT INTO service_visits (task_id, visited_at, attended_by, helpers, created_by, created_at)
SELECT t.id, IF(DATE(t.done_at) = e.work_date, t.done_at, e.work_date), COALESCE(t.done_by, s.name), t.helpers, COALESCE(t.done_by, s.name), e.created_at
FROM service_tasks t
JOIN hr_auto_entries e ON e.id = (SELECT MIN(x.id) FROM hr_auto_entries x WHERE x.source = 'task' AND x.source_id = t.id)
JOIN staff s ON s.id = e.user_id
ORDER BY t.id;

UPDATE hr_auto_entries e JOIN service_visits v ON v.task_id = e.source_id SET e.source = 'visit', e.source_id = v.id WHERE e.source = 'task';

SELECT COUNT(*) AS attendances_from_tasks_already_done FROM service_visits WHERE task_id IS NOT NULL;
