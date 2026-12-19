-- update-46 (19 Dec 2026): service reports on a client's own machine, and a power option per report.
-- Run once in phpMyAdmin on the rentaltrack database. Safe on existing data: new columns only.
ALTER TABLE inspection_reports
  ADD COLUMN client_machine   TINYINT(1)   NOT NULL DEFAULT 0 AFTER machine_id,  -- 1 = not one of our machines
  ADD COLUMN client_model     VARCHAR(255) NULL AFTER client_machine,             -- typed in for a client's machine
  ADD COLUMN client_serial_no VARCHAR(255) NULL AFTER client_model,
  ADD COLUMN power_type       VARCHAR(10)  NULL AFTER boom_type;                  -- DC / RT (boom, scissor), AC / DC (AWP)
