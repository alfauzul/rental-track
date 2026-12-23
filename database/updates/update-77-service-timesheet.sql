-- update-77-service-timesheet (23 Dec 2026): service calls take several visits, "who helped" on service work,
-- and service work is added to people's HR timesheets automatically (zul).
-- Run ONCE in phpMyAdmin on the rentaltrack database, BEFORE extracting the zip. Needs update-64 (HR) and update-76.

SET NAMES utf8mb4;

-- Each time someone went to a service call. service_calls.attended_at / attended_by follow the first visit.
CREATE TABLE service_visits (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  call_id     BIGINT UNSIGNED NOT NULL,
  visited_at  DATETIME NOT NULL,
  attended_by VARCHAR(255),
  helpers     TEXT,                       -- JSON list of staff ids
  work_done   TEXT,
  created_by  VARCHAR(255),
  created_at  DATETIME,                   -- NULL: made from the attendance recorded before update-77, never put on timesheets
  updated_at  DATETIME,
  deleted_at  DATETIME,
  KEY service_visits_call (call_id, visited_at),
  FOREIGN KEY (call_id) REFERENCES service_calls (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO service_visits (call_id, visited_at, attended_by)
SELECT id, attended_at, attended_by FROM service_calls WHERE attended_at IS NOT NULL ORDER BY id;

ALTER TABLE inspection_reports ADD COLUMN helpers TEXT AFTER inspected_by_name;   -- JSON list of staff ids
ALTER TABLE service_tasks ADD COLUMN helpers TEXT AFTER done_at;                  -- JSON list of staff ids

-- An auto-added activity keeps its "please review" label until the person opens and saves it.
ALTER TABLE hr_timesheet_items ADD COLUMN needs_review BOOLEAN NOT NULL DEFAULT FALSE;

-- One row per person and piece of service work, so completing something twice never adds it twice.
CREATE TABLE hr_auto_entries (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  source     ENUM('report','visit','task') NOT NULL,
  source_id  BIGINT UNSIGNED NOT NULL,
  user_id    BIGINT UNSIGNED NOT NULL,
  work_date  DATE NOT NULL,
  item_id    INT,                         -- the timesheet activity (it may since have been removed by the person)
  held       BOOLEAN NOT NULL DEFAULT FALSE,  -- the day could not take it (sent, approved, locked, leave, late): waiting for the person
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY one_each (source, source_id, user_id),
  KEY (user_id, work_date),
  FOREIGN KEY (user_id) REFERENCES staff (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SELECT COUNT(*) AS first_visits_from_past_calls FROM service_visits;
