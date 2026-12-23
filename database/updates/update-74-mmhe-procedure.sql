-- update-74-mmhe-procedure (23 Dec 2026): "MMHE Procedure" tick on a rental job and its five paperwork steps (zul).
-- Run once in phpMyAdmin on the rentaltrack database, before uploading the zip.
ALTER TABLE rental_jobs
  ADD COLUMN mmhe BOOLEAN NOT NULL DEFAULT FALSE AFTER remarks;

ALTER TABLE mmhe_paperwork
  ADD COLUMN cpc_id VARCHAR(255) NULL AFTER cpc_submitted,
  ADD COLUMN updated_by VARCHAR(255) NULL AFTER cpc_id,
  ADD COLUMN updated_at DATETIME NULL AFTER updated_by;

-- Tags the jobs that had "MMHE Procedure = Yes" in Glide (checked against the Glide export). Their project names
-- and the steps already ticked came over with the first import. updated_at = updated_at keeps "last updated" as it was.
UPDATE rental_jobs j JOIN clients c ON c.id = j.client_id
SET j.mmhe = 1, j.updated_at = j.updated_at
WHERE c.name LIKE 'MMHE%'
  AND (TRIM(COALESCE(j.mmhe_project, '')) <> '' OR j.glide_row_id = '3k0rhqE2Qoygdc0efTuLuQ'
       OR EXISTS (SELECT 1 FROM mmhe_paperwork p WHERE p.job_id = j.id));

SELECT COUNT(*) AS jobs_tagged_mmhe FROM rental_jobs WHERE mmhe = 1 AND deleted_at IS NULL;

-- Jobs for an MMHE client that are not tagged, newest first. If one follows the MMHE procedure, tick it in Rental > job > Edit.
SELECT j.id AS job_no, c.name AS client, j.start_date, j.end_date FROM rental_jobs j JOIN clients c ON c.id = j.client_id
WHERE c.name LIKE 'MMHE%' AND j.mmhe = 0 AND j.deleted_at IS NULL ORDER BY j.start_date DESC;
