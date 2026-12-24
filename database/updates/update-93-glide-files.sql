-- update-93-glide-files (25 Dec 2026): list of the documents still stored in Glide, to move them to Google Drive (zul).
-- Run once in phpMyAdmin on the rentaltrack database. Safe: adds one table, no data changed. Can be run twice.
-- The app fills the list itself when an admin opens Settings > Google Drive, and keeps it afterwards as the record of
-- which Glide link became which Drive file.
CREATE TABLE IF NOT EXISTS glide_files (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  url           VARCHAR(500) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  folder        TEXT NOT NULL,                -- JSON list of folder names under "Rental Track" on Drive
  name          VARCHAR(255) NOT NULL,        -- file name on Drive
  status        ENUM('waiting','moved','failed') NOT NULL DEFAULT 'waiting',
  mime          VARCHAR(100),
  bytes         BIGINT UNSIGNED,
  drive_id      VARCHAR(80),
  upload_url    TEXT,                         -- Google's address for an upload that is not finished yet
  attempts      TINYINT UNSIGNED NOT NULL DEFAULT 0,
  error         VARCHAR(500),
  claim         VARCHAR(40),                  -- taken by one worker until claimed_until
  claimed_until DATETIME,
  moved_at      DATETIME,
  UNIQUE KEY (url),
  KEY (status, claimed_until),
  KEY (drive_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
