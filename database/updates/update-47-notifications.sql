-- update-47 (19 Dec 2026): stay signed in 30 days, notifications (bell list + phone alerts).
-- Run once in phpMyAdmin on the rentaltrack database BEFORE uploading the update-47 files.
-- Safe on existing data: new columns and new tables only.

-- "Keep me signed in" cookie (30 days), and each person's notification choices.
ALTER TABLE staff
  ADD COLUMN remember_token  VARCHAR(100) NULL AFTER password,
  ADD COLUMN notify_enabled  TINYINT(1)   NOT NULL DEFAULT 1 AFTER last_login_at,  -- 0 = all notifications off
  ADD COLUMN notify_off      VARCHAR(500) NULL AFTER notify_enabled;               -- kinds switched off, comma list

-- The bell list: one row per person per notification.
CREATE TABLE user_notifications (
  id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  staff_id   BIGINT UNSIGNED NOT NULL,
  type       VARCHAR(40)  NOT NULL,
  ref        VARCHAR(60)  NULL,           -- same thing again (e.g. a machine's PMA countdown) replaces the old row
  title      VARCHAR(255) NOT NULL,
  body       TEXT         NULL,
  url        VARCHAR(500) NULL,
  created_at DATETIME     NOT NULL,
  read_at    DATETIME     NULL,
  KEY user_notifications_staff (staff_id, read_at, created_at),
  KEY user_notifications_ref (type, ref),
  FOREIGN KEY (staff_id) REFERENCES staff (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Phones and computers where a person allowed alerts.
CREATE TABLE push_subscriptions (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  staff_id      BIGINT UNSIGNED NOT NULL,
  endpoint      TEXT         NOT NULL,
  endpoint_hash CHAR(64)     NOT NULL UNIQUE,  -- sha256 of endpoint
  p256dh        VARCHAR(255) NOT NULL,
  auth          VARCHAR(255) NOT NULL,
  device        VARCHAR(255) NULL,             -- e.g. "Android phone", shown on the settings page
  created_at    DATETIME     NOT NULL,
  last_used_at  DATETIME     NULL,
  FOREIGN KEY (staff_id) REFERENCES staff (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
