-- update-79-timesheet-setting (23 Dec 2026): HR admins choose who submits timesheets (zul).
-- Run ONCE in phpMyAdmin on the rentaltrack database, BEFORE extracting the zip. Needs update-64 (HR) and update-77.
-- Everyone keeps submitting timesheets until an HR admin changes it in HR Admin > Staff.

SET NAMES utf8mb4;

ALTER TABLE hr_profiles ADD COLUMN needs_timesheet BOOLEAN NOT NULL DEFAULT TRUE AFTER in_hr;

CREATE OR REPLACE VIEW hr_people AS
SELECT s.id, p.emp_no, s.name AS full_name, p.short_name, COALESCE(p.short_name, s.name) AS name, s.email, s.phone,
  p.role, p.work_type, p.supervisor_id, p.join_date, p.photo, p.in_hr, p.needs_timesheet, s.active AS can_sign_in, (s.active AND p.in_hr) AS active
FROM staff s JOIN hr_profiles p ON p.staff_id = s.id;

SELECT COUNT(*) AS people_submitting_timesheets FROM hr_people WHERE active = 1 AND needs_timesheet = 1;
