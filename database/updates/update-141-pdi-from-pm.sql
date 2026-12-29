-- update-141 (29 Dec 2026): a completed PM also makes the machine's PDI (zul).
-- Run in phpMyAdmin on the rentaltrack database, BEFORE extracting the zip: the new files need this column.
-- Adds inspection_reports.combined_pm_id (the PM a PDI was made from). No data is changed. Safe to run again.
SET @have = (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'inspection_reports' AND column_name = 'combined_pm_id');
SET @sql = IF(@have = 0, 'ALTER TABLE inspection_reports ADD COLUMN combined_pm_id BIGINT UNSIGNED NULL, ADD KEY combined_pm_id (combined_pm_id)', 'SELECT 1');
PREPARE add_column FROM @sql;
EXECUTE add_column;
DEALLOCATE PREPARE add_column;
SELECT COUNT(*) AS service_reports, COUNT(combined_pm_id) AS pdi_made_from_pm FROM inspection_reports;
