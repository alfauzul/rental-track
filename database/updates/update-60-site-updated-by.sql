-- update-60-site-updated-by (20 Dec 2026): anyone can update a rental job's site from the job page;
-- when it isn't the sales PIC, the site section shows "Site last updated by ..." (zul).
-- Run once in phpMyAdmin on the rentaltrack database. Safe: adds two columns, no data changed.
ALTER TABLE rental_jobs
  ADD COLUMN site_updated_by VARCHAR(255) NULL AFTER site_pic_phone,
  ADD COLUMN site_updated_at DATETIME NULL AFTER site_updated_by;
