-- update-50-workshop-task (19 Dec 2026): workshop tasks open on their own page, where staff
-- edit the task and add progress updates (notes + photos) until it is done (zul).
-- Run once in phpMyAdmin on the rentaltrack database. Safe: adds a new table, no data changed.
CREATE TABLE IF NOT EXISTS service_task_updates (
  id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  task_id    BIGINT UNSIGNED NOT NULL,
  note       TEXT,
  photo_ids  TEXT,                       -- JSON list of Google Drive file ids
  added_by   VARCHAR(255), added_at DATETIME,
  edited_by  VARCHAR(255), edited_at DATETIME,
  deleted_at DATETIME,
  KEY service_task_updates_task (task_id, added_at),
  FOREIGN KEY (task_id) REFERENCES service_tasks (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
