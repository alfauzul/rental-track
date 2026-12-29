-- update-152 (29 Dec 2026): records of the office attendance clock, uploaded as its Excel "Timecard Report", next to the timesheets (zul).
-- Run in phpMyAdmin on the rentaltrack database, BEFORE extracting the zip: the new files need these two tables.
-- Adds two empty tables. No data is changed. Safe to run again.
CREATE TABLE IF NOT EXISTS hr_clock_uploads (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  file_name   VARCHAR(200) NOT NULL,
  file        VARCHAR(160),
  uploaded_by VARCHAR(255) NOT NULL,
  uploaded_at DATETIME NOT NULL,
  from_date   DATE NOT NULL,
  to_date     DATE NOT NULL,
  result      TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hr_clock_days (
  user_id   BIGINT UNSIGNED NOT NULL,
  work_date DATE NOT NULL,
  in_time   TIME,
  out_time  TIME,
  upload_id INT NOT NULL,
  PRIMARY KEY (user_id, work_date),
  FOREIGN KEY (user_id) REFERENCES staff (id),
  FOREIGN KEY (upload_id) REFERENCES hr_clock_uploads (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SHOW TABLES LIKE 'hr_clock_%';
