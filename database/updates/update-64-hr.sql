-- update-64-hr (22 Dec 2026): the HR App becomes the HR section of Rental Track (zul).
-- Run once in phpMyAdmin on the rentaltrack database, BEFORE extracting the zip. Adds new hr_ tables only.
-- People sign in with their Rental Track account; hr_profiles holds what HR needs to know about them.

SET NAMES utf8mb4;

CREATE TABLE hr_profiles (
  staff_id      BIGINT UNSIGNED PRIMARY KEY,
  in_hr         BOOLEAN NOT NULL DEFAULT TRUE,        -- FALSE: no HR menu, not in HR lists
  emp_no        VARCHAR(30) NOT NULL DEFAULT '',
  short_name    VARCHAR(30),
  role          ENUM('staff','supervisor','admin') NOT NULL DEFAULT 'staff',  -- HR role, separate from the Rental Track role
  work_type     VARCHAR(30) NOT NULL DEFAULT 'office',
  supervisor_id BIGINT UNSIGNED,                      -- approves this person's requests
  join_date     DATE,
  photo         VARCHAR(160),
  KEY (supervisor_id),
  FOREIGN KEY (staff_id) REFERENCES staff (id) ON DELETE CASCADE,
  FOREIGN KEY (supervisor_id) REFERENCES staff (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Records below block deleting the person (no cascade): attendance, leave and hours must not vanish.
CREATE TABLE hr_attendance (
  id        INT AUTO_INCREMENT PRIMARY KEY,
  user_id   BIGINT UNSIGNED NOT NULL,
  in_at     DATETIME NOT NULL,
  in_photo  VARCHAR(160) NOT NULL,
  out_at    DATETIME,
  out_photo VARCHAR(160),
  KEY (user_id, in_at),
  FOREIGN KEY (user_id) REFERENCES staff (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE hr_leaves (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  user_id       BIGINT UNSIGNED NOT NULL,
  type          ENUM('annual','compassionate','exam','maternity','nonpay','emergency','medical','hospitalization') NOT NULL,
  start_date    DATE NOT NULL,
  end_date      DATE NOT NULL,
  days          DECIMAL(4,1) NOT NULL,
  remarks       VARCHAR(255) NOT NULL DEFAULT '',
  address       VARCHAR(255) NOT NULL DEFAULT '',
  attachment    VARCHAR(160),
  status        ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
  approver_id   BIGINT UNSIGNED,
  decision_note VARCHAR(255),
  decided_at    DATETIME,
  KEY (user_id, start_date),
  KEY (status),
  FOREIGN KEY (user_id) REFERENCES staff (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE hr_timeoffs (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  user_id       BIGINT UNSIGNED NOT NULL,
  off_date      DATE NOT NULL,
  start_time    TIME NOT NULL,
  end_time      TIME NOT NULL,
  hours         DECIMAL(4,2) NOT NULL,
  remarks       VARCHAR(255) NOT NULL DEFAULT '',
  status        ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
  approver_id   BIGINT UNSIGNED,
  decision_note VARCHAR(255),
  decided_at    DATETIME,
  KEY (user_id, off_date),
  KEY (status),
  FOREIGN KEY (user_id) REFERENCES staff (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE hr_timesheets (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  user_id       BIGINT UNSIGNED NOT NULL,
  work_date     DATE NOT NULL,
  hours         DECIMAL(4,2) NOT NULL DEFAULT 0,
  notes         VARCHAR(255) NOT NULL DEFAULT '',
  status        ENUM('draft','pending','approved','rejected') NOT NULL DEFAULT 'pending',
  approver_id   BIGINT UNSIGNED,
  decision_note VARCHAR(255),
  decided_at    DATETIME,
  late_on       DATE,                                 -- the day it was created, when created more than 3 days late
  UNIQUE KEY one_per_day (user_id, work_date),
  KEY (status),
  FOREIGN KEY (user_id) REFERENCES staff (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE hr_timesheet_items (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  ts_id       INT NOT NULL,
  activity    VARCHAR(80) NOT NULL,
  loc         ENUM('in_house','on_site'),
  issue_no    VARCHAR(60) NOT NULL DEFAULT '',
  site        VARCHAR(80) NOT NULL,
  site_detail VARCHAR(120) NOT NULL DEFAULT '',
  owner_name  VARCHAR(80) NOT NULL,
  machine_id  VARCHAR(80) NOT NULL,                   -- as typed; the form suggests Fleet unit IDs
  hours       DECIMAL(4,2) NOT NULL,
  description VARCHAR(500) NOT NULL,
  KEY (ts_id),
  FOREIGN KEY (ts_id) REFERENCES hr_timesheets (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- HR's own figures for one person and year; NULL = worked out automatically.
CREATE TABLE hr_leave_years (
  user_id     BIGINT UNSIGNED NOT NULL,
  year        SMALLINT NOT NULL,
  entitled    DECIMAL(5,1),
  accumulated DECIMAL(5,1),
  prev        DECIMAL(5,1),
  note        VARCHAR(200) NOT NULL DEFAULT '',
  updated_by  BIGINT UNSIGNED,
  updated_at  DATETIME,
  PRIMARY KEY (user_id, year),
  FOREIGN KEY (user_id) REFERENCES staff (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE hr_worktypes (
  code  VARCHAR(30) PRIMARY KEY,
  label VARCHAR(60) NOT NULL,
  sort  INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE hr_worktime_days (
  work_type    VARCHAR(30) NOT NULL,
  dow          TINYINT NOT NULL,                      -- 1 = Monday ... 7 = Sunday
  is_work      BOOLEAN NOT NULL DEFAULT TRUE,
  start_time   TIME NOT NULL,
  end_time     TIME NOT NULL,
  break_min    INT NOT NULL DEFAULT 0,
  normal_hours DECIMAL(4,2) NOT NULL,
  PRIMARY KEY (work_type, dow)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE hr_holidays (
  hdate DATE PRIMARY KEY,
  name  VARCHAR(120) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE hr_ts_options (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  kind       ENUM('activity','site','owner') NOT NULL,
  label      VARCHAR(80) NOT NULL,
  sort       INT NOT NULL DEFAULT 0,
  ask_detail BOOLEAN NOT NULL DEFAULT FALSE,
  UNIQUE KEY one_label (kind, label)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE hr_month_locks (
  ym        CHAR(7) PRIMARY KEY,
  locked_by BIGINT UNSIGNED NOT NULL,
  locked_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE hr_audit_log (
  id        INT AUTO_INCREMENT PRIMARY KEY,
  at        DATETIME NOT NULL,
  actor_id  BIGINT UNSIGNED NOT NULL,
  action    VARCHAR(40) NOT NULL,
  target    VARCHAR(40) NOT NULL,
  target_id BIGINT,
  detail    VARCHAR(500) NOT NULL DEFAULT '',
  KEY (at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per person known to HR: Rental Track account + HR profile.
CREATE VIEW hr_people AS
SELECT s.id, p.emp_no, s.name AS full_name, p.short_name, COALESCE(p.short_name, s.name) AS name, s.email, s.phone,
  p.role, p.work_type, p.supervisor_id, p.join_date, p.photo, p.in_hr, s.active AS can_sign_in, (s.active AND p.in_hr) AS active
FROM staff s JOIN hr_profiles p ON p.staff_id = s.id;

-- ---- Starting settings (as in the HR App on 22 Dec 2026) ------------------------------------------
INSERT INTO hr_worktypes (code, label, sort) VALUES
  ('office','Office',1),
  ('workshop','Workshop',2);
INSERT INTO hr_worktime_days (work_type, dow, is_work, start_time, end_time, break_min, normal_hours) VALUES
  ('office',1,1,'08:30:00','17:30:00',60,8.00),
  ('office',2,1,'08:30:00','17:30:00',60,8.00),
  ('office',3,1,'08:30:00','17:30:00',60,8.00),
  ('office',4,1,'08:30:00','17:30:00',60,8.00),
  ('office',5,1,'08:30:00','17:30:00',60,8.00),
  ('office',6,0,'08:30:00','17:30:00',60,0.00),
  ('office',7,0,'08:30:00','17:30:00',60,0.00),
  ('workshop',1,1,'08:30:00','17:30:00',60,8.00),
  ('workshop',2,1,'08:30:00','17:30:00',60,8.00),
  ('workshop',3,1,'08:30:00','17:30:00',60,8.00),
  ('workshop',4,1,'08:30:00','17:30:00',60,8.00),
  ('workshop',5,1,'08:30:00','17:30:00',60,8.00),
  ('workshop',6,1,'08:30:00','12:30:00',0,4.00),
  ('workshop',7,0,'08:00:00','17:00:00',60,0.00);
INSERT INTO hr_ts_options (id, kind, label, sort, ask_detail) VALUES
  (1,'activity','Service / PDI',1,0),
  (2,'activity','Inspection / Repair / Troubleshoot',2,0),
  (3,'activity','Cleaning / Painting',3,0),
  (4,'activity','Mob / Demob',4,0),
  (5,'activity','PMA',5,0),
  (6,'activity','Training',6,0),
  (7,'activity','Travelling',7,0),
  (8,'activity','In-House Training',8,0),
  (9,'activity','Stand-by(local)',9,0),
  (10,'activity','Stand-by(o/station)',10,0),
  (11,'activity','Parts Delivery',11,0),
  (12,'activity','Housekeeping',12,0),
  (13,'activity','Misc',13,0),
  (14,'site','iParc',1,0),
  (15,'site','BK',2,0),
  (16,'site','MMHE',3,0),
  (17,'site','Site (local)',4,1),
  (18,'site','Site (o/station)',5,1),
  (19,'owner','Own',1,0),
  (20,'owner','Client',2,0),
  (21,'owner','XRent',3,0),
  (22,'owner','NA',4,0);

-- ---- People ---------------------------------------------------------------------------------------
-- Everyone gets a profile. "View only" accounts (mostly outside people from the old Glide app) start outside HR.
INSERT INTO hr_profiles (staff_id, in_hr, work_type)
SELECT id, role <> 'view_only', IF(role = 'service', 'workshop', 'office') FROM staff;

-- Supervisor: the one already recorded in Team access, when exactly one active person has that name.
UPDATE hr_profiles p
JOIN staff s ON s.id = p.staff_id
JOIN (SELECT MIN(id) AS id, name FROM staff WHERE active = 1 AND role <> 'view_only' GROUP BY name HAVING COUNT(*) = 1) b ON b.name = s.supervisor
SET p.supervisor_id = b.id
WHERE b.id <> s.id;

UPDATE hr_profiles p
JOIN (SELECT DISTINCT x.supervisor_id AS id FROM hr_profiles x JOIN staff t ON t.id = x.staff_id
      WHERE x.supervisor_id IS NOT NULL AND x.in_hr = 1 AND t.active = 1) b ON b.id = p.staff_id
SET p.role = 'supervisor';

-- People who already chose their own Home favourites get HR added at the end (they can remove it again).
UPDATE staff s JOIN hr_profiles p ON p.staff_id = s.id
SET s.home_favourites = CONCAT(LEFT(s.home_favourites, CHAR_LENGTH(s.home_favourites) - 1), ',"hr"]')
WHERE p.in_hr = 1 AND s.home_favourites LIKE '["%"]' AND s.home_favourites NOT LIKE '%"hr"%'
  AND CHAR_LENGTH(s.home_favourites) - CHAR_LENGTH(REPLACE(s.home_favourites, ',', '')) < 10;
