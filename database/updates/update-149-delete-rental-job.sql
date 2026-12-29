-- update-149 (29 Dec 2026): Admin can delete any rental job, with the records of it they choose, and restore it (zul).
-- Run in phpMyAdmin on the rentaltrack database, BEFORE extracting the zip: the new files need this column.
-- Adds rental_jobs.deleted_with: what was deleted together with a job, so Restore brings back exactly that.
-- No data is changed. Safe to run again.
SET @have = (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'rental_jobs' AND column_name = 'deleted_with');
SET @sql = IF(@have = 0, 'ALTER TABLE rental_jobs ADD COLUMN deleted_with MEDIUMTEXT NULL', 'SELECT 1');
PREPARE add_column FROM @sql;
EXECUTE add_column;
DEALLOCATE PREPARE add_column;
SELECT COUNT(*) AS rental_jobs, COALESCE(SUM(deleted_with IS NOT NULL), 0) AS can_be_restored FROM rental_jobs;
