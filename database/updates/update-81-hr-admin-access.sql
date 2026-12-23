-- update-81-hr-admin-access (23 Dec 2026): HR Admin becomes an access level (None, View, Edit) in Team access (zul).
-- Run in phpMyAdmin on the rentaltrack database, BEFORE extracting the zip. Needs update-64 (HR) and update-79. Safe to run again.
-- Today's HR admins get Edit. Everyone else starts at None, Rental Track admins too.

SET NAMES utf8mb4;

ALTER TABLE role_defaults MODIFY module ENUM('rental','move','service','accounts','back_charge','master','reports','hr_admin') NOT NULL;
ALTER TABLE staff_access MODIFY module ENUM('rental','move','service','accounts','back_charge','master','reports','hr_admin') NOT NULL;

INSERT IGNORE INTO role_defaults (role, module, level) VALUES
  ('admin','hr_admin','none'),('sales','hr_admin','none'),('accounts','hr_admin','none'),('logistics','hr_admin','none'),('service','hr_admin','none'),('view_only','hr_admin','none');

INSERT IGNORE INTO staff_access (staff_id, module, level) SELECT staff_id, 'hr_admin', 'edit' FROM hr_profiles WHERE role = 'admin';
UPDATE hr_profiles SET role = 'supervisor' WHERE role = 'admin';

CREATE OR REPLACE VIEW hr_people AS
SELECT s.id, p.emp_no, s.name AS full_name, p.short_name, COALESCE(p.short_name, s.name) AS name, s.email, s.phone,
  CASE WHEN COALESCE(a.level, d.level) = 'edit' THEN 'admin' WHEN p.role = 'staff' THEN 'staff' ELSE 'supervisor' END COLLATE utf8mb4_unicode_ci AS role,
  COALESCE(a.level, d.level, 'none') AS hr_admin,
  p.work_type, p.supervisor_id, p.join_date, p.photo, p.in_hr, p.needs_timesheet, s.active AS can_sign_in, (s.active AND p.in_hr) AS active
FROM staff s JOIN hr_profiles p ON p.staff_id = s.id
LEFT JOIN staff_access a ON a.staff_id = s.id AND a.module = 'hr_admin'
LEFT JOIN role_defaults d ON d.role = s.role AND d.module = 'hr_admin';

SELECT full_name AS can_edit_hr_admin, email FROM hr_people WHERE hr_admin = 'edit' ORDER BY full_name;
