-- update-153 (29 Dec 2026): a supervisor's reject comments stay on the timesheet day until it is approved (zul).
-- Run in phpMyAdmin on the rentaltrack database, BEFORE extracting the zip: the new files need this table.
-- Adds one table and copies in the comments of the days that are rejected now. No existing data is changed. Safe to run again.
CREATE TABLE IF NOT EXISTS hr_timesheet_rejects (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  user_id     BIGINT UNSIGNED NOT NULL,
  work_date   DATE NOT NULL,
  note        VARCHAR(255) NOT NULL,
  rejected_by VARCHAR(255) NOT NULL,
  rejected_at DATETIME NOT NULL,
  closed_at   DATETIME,
  KEY (user_id, work_date),
  FOREIGN KEY (user_id) REFERENCES staff (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO hr_timesheet_rejects (user_id, work_date, note, rejected_by, rejected_at)
SELECT t.user_id, t.work_date, t.decision_note, COALESCE(s.name, 'Supervisor'), COALESCE(t.decided_at, NOW())
FROM hr_timesheets t LEFT JOIN staff s ON s.id = t.approver_id
WHERE t.status = 'rejected' AND t.decision_note <> '' AND t.decision_note <> 'Edited by HR'
  AND NOT EXISTS (SELECT 1 FROM hr_timesheet_rejects r WHERE r.user_id = t.user_id AND r.work_date = t.work_date);

SELECT COUNT(*) AS reject_comments_kept FROM hr_timesheet_rejects;
