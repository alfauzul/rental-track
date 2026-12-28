-- update-131 (28 Dec 2026): machines can be deleted from the fleet and restored (zul).
-- Run in phpMyAdmin on the rentaltrack database, BEFORE extracting the zip: the new files need these two columns.
-- Adds machines.deleted_at and machines.deleted_by. No data is changed. Safe to run again.
SET @have = (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'machines' AND column_name = 'deleted_at');
SET @sql = IF(@have = 0, 'ALTER TABLE machines ADD COLUMN deleted_at DATETIME NULL, ADD COLUMN deleted_by VARCHAR(255) NULL', 'SELECT 1');
PREPARE add_columns FROM @sql;
EXECUTE add_columns;
DEALLOCATE PREPARE add_columns;
SELECT COUNT(*) AS machines, COALESCE(SUM(deleted_at IS NOT NULL), 0) AS deleted FROM machines;
