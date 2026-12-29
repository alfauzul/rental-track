-- Rental Track: MySQL schema (Phase 1)
-- Works on MySQL 8.0+ and MariaDB 10.6+ (the versions Exabytes servers offer).
-- Replaces the Glide "Rental Track" and "Service Application" apps.
-- Every imported row keeps its Glide row id in glide_row_id for tracing.
-- Glide's Delete / Delete By / Delete Date become deleted_at / deleted_by (soft delete).
-- Access rules (role + per-module none/view/edit) are enforced by the app, using role_defaults and staff_access.

SET NAMES utf8mb4;

-- ---------------------------------------------------------------- people, sign-in and access
CREATE TABLE staff (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(255) NOT NULL,
  email         VARCHAR(190) UNIQUE,
  phone         VARCHAR(255),
  role          ENUM('admin','sales','accounts','logistics','service','view_only') NOT NULL DEFAULT 'view_only',
  supervisor    VARCHAR(255),
  active        BOOLEAN NOT NULL DEFAULT TRUE,
  signature_url TEXT,
  password      VARCHAR(255),                -- bcrypt hash; NULL until the person sets one by "Forgot your password?"
  remember_token VARCHAR(100),               -- "stay signed in" cookie, 30 days (update-47)
  must_change_password BOOLEAN NOT NULL DEFAULT FALSE, -- TRUE after an admin gives a temporary password
  last_login_at DATETIME,
  last_active_at DATETIME,                   -- last time they used the app, to the minute (update-102)
  online_until  DATETIME,                    -- shown as online until then; NULL after signing out (update-102)
  notify_enabled BOOLEAN NOT NULL DEFAULT TRUE, -- notifications on/off (update-47)
  notify_off    VARCHAR(500),                -- notification kinds switched off, comma list (update-47)
  home_favourites TEXT,                      -- own "My favourites" tile keys, JSON list in order; NULL = standard set (update-63)
  side_menu     TEXT,                        -- own side menu, JSON {order, hidden}; NULL = Admin's default (update-91)
  table_columns TEXT,                        -- own columns per table, JSON {table: [hidden keys]}; NULL = standard set of the role (update-150)
  glide_row_id  VARCHAR(64) UNIQUE,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- "Forgot your password?" links: one row per email, token stored hashed, valid 60 minutes.
CREATE TABLE password_reset_tokens (
  email      VARCHAR(190) PRIMARY KEY,
  token      VARCHAR(255) NOT NULL,
  created_at DATETIME
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE role_defaults (
  role   ENUM('admin','sales','accounts','logistics','service','view_only') NOT NULL,
  module ENUM('rental','move','service','accounts','back_charge','master','reports','hr_admin') NOT NULL,
  level  ENUM('none','view','edit') NOT NULL,
  PRIMARY KEY (role, module)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-person overrides; a module with no row here uses the role default.
CREATE TABLE staff_access (
  staff_id BIGINT UNSIGNED NOT NULL,
  module   ENUM('rental','move','service','accounts','back_charge','master','reports','hr_admin') NOT NULL,
  level    ENUM('none','view','edit') NOT NULL,
  PRIMARY KEY (staff_id, module),
  FOREIGN KEY (staff_id) REFERENCES staff (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO role_defaults (role, module, level) VALUES
  ('admin','rental','edit'),('admin','move','edit'),('admin','service','edit'),('admin','accounts','edit'),('admin','back_charge','edit'),('admin','master','edit'),('admin','reports','edit'),
  ('sales','rental','edit'),('sales','move','view'),('sales','service','view'),('sales','accounts','view'),('sales','back_charge','edit'),('sales','master','view'),('sales','reports','view'),
  ('accounts','rental','view'),('accounts','move','view'),('accounts','service','view'),('accounts','accounts','edit'),('accounts','back_charge','edit'),('accounts','master','view'),('accounts','reports','view'),
  ('logistics','rental','view'),('logistics','move','edit'),('logistics','service','view'),('logistics','accounts','none'),('logistics','back_charge','none'),('logistics','master','view'),('logistics','reports','none'),
  ('service','rental','view'),('service','move','view'),('service','service','edit'),('service','accounts','none'),('service','back_charge','view'),('service','master','view'),('service','reports','none'),
  ('view_only','rental','view'),('view_only','move','view'),('view_only','service','view'),('view_only','accounts','none'),('view_only','back_charge','none'),('view_only','master','none'),('view_only','reports','none'),
  -- HR Admin starts at None for every role, Admin too: it opens everyone's leave and medical records (update-81).
  ('admin','hr_admin','none'),('sales','hr_admin','none'),('accounts','hr_admin','none'),('logistics','hr_admin','none'),('service','hr_admin','none'),('view_only','hr_admin','none');

-- Effective access: override if set, else the role default.
CREATE VIEW staff_effective_access AS
SELECT s.id AS staff_id, d.module, COALESCE(a.level, d.level) AS level
FROM staff s
JOIN role_defaults d ON d.role = s.role
LEFT JOIN staff_access a ON a.staff_id = s.id AND a.module = d.module;

-- ---------------------------------------------------------------- master data
CREATE TABLE depots (
  id   BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO depots (name) VALUES ('Bukit Kemuning'), ('I-Parc'), ('MMHE');

CREATE TABLE clients (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(255) NOT NULL,
  customer_type VARCHAR(255),
  pic_name      VARCHAR(255),
  phone         VARCHAR(255),
  email         VARCHAR(255),
  address_line1 VARCHAR(255),
  address_line2 VARCHAR(255),
  city          VARCHAR(255),
  postcode      VARCHAR(255),
  state         VARCHAR(255),
  full_address  TEXT,
  sales_pic     VARCHAR(255),
  notes         TEXT,
  payment_term_days INT,
  glide_row_id  VARCHAR(64) UNIQUE,
  deleted_at    DATETIME,
  deleted_by    VARCHAR(255),
  KEY (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE machines (
  id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  unit_id          VARCHAR(190) NOT NULL UNIQUE,      -- e.g. EB48-45E
  model            VARCHAR(255),                      -- e.g. Z-45/25J DC
  serial_no        VARCHAR(255),
  machine_type     ENUM('boom_lift','scissor_lift','awp','other') NOT NULL DEFAULT 'other',
  boom_type        VARCHAR(255),                      -- Power option: DC / RT, or DC / AC for AWP (update-137; was IC / DC)
  category         VARCHAR(60),                       -- e.g. ScissorElectric19: picked from the list or typed new in Fleet (update-67)
  ownership        ENUM('own_fleet','cross_rent') NOT NULL DEFAULT 'own_fleet',
  depot_id         BIGINT UNSIGNED,
  engine_model     VARCHAR(255),
  manufacture_year SMALLINT,
  own_date         DATE,
  pma_no           VARCHAR(255),
  pma_expiry       DATE,
  pma_certificate_url TEXT,
  pma_renewal_status  VARCHAR(255),
  pma_renewal_submitted DATE,
  mmhe_epass       VARCHAR(255),                      -- old free text from Glide, no longer shown (update-73)
  mmhe_epass_tracked BOOLEAN NOT NULL DEFAULT FALSE,  -- "Track MMHE e-Pass": listed on the MMHE e-Pass page
  mmhe_epass_expiry  DATE,
  operator_manual_url TEXT,
  parts_manual_url    TEXT,
  service_manual_url  TEXT,
  hidden           BOOLEAN NOT NULL DEFAULT FALSE,
  in_fleet         BOOLEAN NOT NULL DEFAULT TRUE,    -- counted in fleet totals (Glide "Average Active")
  current_hourmeter DECIMAL(10,1),                   -- latest reading from any report or movement
  glide_row_id     VARCHAR(64) UNIQUE,
  created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  deleted_at       DATETIME,                          -- deleted from the fleet, can be restored (update-131)
  deleted_by       VARCHAR(255),
  KEY machines_category (category),
  FOREIGN KEY (depot_id) REFERENCES depots (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE rate_card (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  model         VARCHAR(255) NOT NULL,
  machine_type  ENUM('boom_lift','scissor_lift','awp','other'),
  ownership     ENUM('own_fleet','cross_rent') NOT NULL DEFAULT 'own_fleet',
  monthly_rate  DECIMAL(12,2), monthly_cross_rent DECIMAL(12,2),
  weekly_rate   DECIMAL(12,2), weekly_cross_rent  DECIMAL(12,2),
  daily_rate    DECIMAL(12,2), daily_cross_rent   DECIMAL(12,2)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE drivers (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name         VARCHAR(255) NOT NULL,
  ic_number    VARCHAR(255),
  phone        VARCHAR(255),
  plate_no     VARCHAR(255),
  company      VARCHAR(255),
  notes        TEXT,
  glide_row_id VARCHAR(64) UNIQUE,
  deleted_at   DATETIME
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE vehicles (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  plate_no     VARCHAR(255) NOT NULL,
  vehicle_type VARCHAR(255),
  tonne        DECIMAL(6,1),
  dimension    VARCHAR(255),
  image_urls   JSON,
  glide_row_id VARCHAR(64) UNIQUE,
  deleted_at   DATETIME
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------- rental jobs
CREATE TABLE rental_jobs (
  id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  machine_id       BIGINT UNSIGNED,
  client_id        BIGINT UNSIGNED,
  sales_pic        VARCHAR(255),
  status           ENUM('tentative','confirmed','cancelled') NOT NULL DEFAULT 'tentative',
  start_date       DATE NOT NULL,
  end_date         DATE NOT NULL,
  mob_date         DATE,
  demob_date       DATE,
  rental_type      ENUM('daily','weekly','monthly') NOT NULL,
  rate             DECIMAL(12,2) NOT NULL,
  billing_anchor   ENUM('start_date','month_end') NOT NULL DEFAULT 'start_date',
  batch_daily_billing BOOLEAN NOT NULL DEFAULT FALSE,   -- one invoice line per job instead of per day
  payment_term_days INT,
  transport        ENUM('delivery','self_collect'),
  transport_charge DECIMAL(12,2) DEFAULT 0,
  site_name        VARCHAR(255),
  site_address     TEXT,
  address_line1    VARCHAR(255), address_line2 VARCHAR(255), city VARCHAR(255), postcode VARCHAR(255), state VARCHAR(255),
  site_map_url     VARCHAR(500),             -- Google Maps link for the site (Glide "Location Link")
  site_lat         DOUBLE,
  site_lng         DOUBLE,
  site_pic_name    VARCHAR(255),
  site_pic_phone   VARCHAR(255),
  site_updated_by  VARCHAR(255),             -- set when someone other than the sales PIC updates the site (update-60)
  site_updated_at  DATETIME,
  remarks          TEXT,
  mmhe             BOOLEAN NOT NULL DEFAULT FALSE,   -- "MMHE Procedure": follows the steps in mmhe_paperwork (update-74)
  mmhe_project     VARCHAR(255),
  replaced_job_id  BIGINT UNSIGNED,          -- machine swap: the job (broken-down machine) this job replaces
  last_alert_date  DATE,                    -- last billing line created (was "Recent Alert Invoice")
  glide_end_date   DATE,                    -- end date Glide billed up to: days after it (extended in the app) are billed here (update-134)
  created_by       VARCHAR(255),
  created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_by       VARCHAR(255),
  updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  glide_row_id     VARCHAR(64) UNIQUE,
  deleted_at       DATETIME,
  deleted_by       VARCHAR(255),
  deleted_with     MEDIUMTEXT,              -- JSON: what was deleted together with the job, for Restore (update-149)
  KEY (machine_id, start_date),
  KEY (client_id),
  FOREIGN KEY (machine_id) REFERENCES machines (id),
  FOREIGN KEY (client_id) REFERENCES clients (id),
  CHECK (end_date >= start_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE job_remarks (
  id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  job_id     BIGINT UNSIGNED NOT NULL,
  author     VARCHAR(255),
  body       TEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  edited_at  DATETIME,
  edited_by  VARCHAR(255),
  deleted_at DATETIME,
  FOREIGN KEY (job_id) REFERENCES rental_jobs (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE movements (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  job_id        BIGINT UNSIGNED,
  machine_id    BIGINT UNSIGNED,
  kind          ENUM('mob','demob','location_transfer') NOT NULL,
  status        ENUM('planned','done','cancelled') NOT NULL DEFAULT 'planned',
  planned_date  DATE,
  done_at       DATETIME,
  done_by       VARCHAR(255),
  transport     ENUM('delivery','self_collect'),
  driver_id     BIGINT UNSIGNED,
  driver_name   VARCHAR(255),  -- a driver not in the Driver list
  vehicle_id    BIGINT UNSIGNED,
  vehicle_no    VARCHAR(255),  -- a vehicle not in the Vehicle list
  pickup_time   VARCHAR(255),
  from_location VARCHAR(255),
  to_location   VARCHAR(255),
  hourmeter     DECIMAL(10,1),
  glide_row_id  VARCHAR(64),
  deleted_at    DATETIME,
  ri_cleared_for DATETIME,    -- DEMOB that needs no RI: its done_at when cleared (one-time, update-151)
  KEY (planned_date),
  FOREIGN KEY (job_id) REFERENCES rental_jobs (id) ON DELETE CASCADE,
  FOREIGN KEY (machine_id) REFERENCES machines (id),
  FOREIGN KEY (driver_id) REFERENCES drivers (id),
  FOREIGN KEY (vehicle_id) REFERENCES vehicles (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE mmhe_paperwork (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  job_id        BIGINT UNSIGNED,
  project_name  VARCHAR(255),
  running_no    VARCHAR(255),
  issue_note    BOOLEAN, issue_note_no VARCHAR(255),
  soc_wdr_submitted BOOLEAN, soc_wdr_approved BOOLEAN, soc_wdr_no VARCHAR(255),
  so_issued     BOOLEAN, so_no VARCHAR(255),
  cpc_submitted BOOLEAN, cpc_id VARCHAR(255),
  updated_by    VARCHAR(255),
  updated_at    DATETIME,
  glide_row_id  VARCHAR(64) UNIQUE,
  FOREIGN KEY (job_id) REFERENCES rental_jobs (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------- accounts
CREATE TABLE invoice_lines (
  id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  job_id            BIGINT UNSIGNED,
  machine_unit_id   VARCHAR(190),            -- kept as text: some historic lines have no job
  client_name       VARCHAR(255),
  period_start      DATE,
  period_end        DATE,
  due_date          DATE NOT NULL,          -- "Invoice Due Date"
  rental_type       ENUM('daily','weekly','monthly'),
  rate              DECIMAL(12,2),
  amount_to_invoice DECIMAL(12,2),          -- calculated by the billing rules
  invoiced          BOOLEAN NOT NULL DEFAULT FALSE,
  invoice_no        VARCHAR(255),
  invoice_date      DATE,
  invoiced_amount   DECIMAL(12,2),
  invoiced_by       VARCHAR(255),
  payment_term_days INT,
  payment_received  BOOLEAN NOT NULL DEFAULT FALSE,
  payment_date      DATE,
  payment_received_by VARCHAR(255),
  payment_remarks   TEXT,
  invoice_first_at  DATETIME,                -- when the invoice was first recorded (Glide "Invoice Date First Update")
  invoice_updated_at DATETIME,               -- last time the invoice details were saved ("Invoiced Date Update")
  payment_updated_at DATETIME,               -- when the payment was recorded ("Payment Received Update Date")
  cn_issued         BOOLEAN NOT NULL DEFAULT FALSE,
  cn_amount         DECIMAL(12,2),
  cn_no             VARCHAR(255),
  cn_date           DATE,
  cn_remarks        TEXT,
  remarks           TEXT,
  credit_for_id     BIGINT UNSIGNED,         -- credit note to issue (early end date): the issued invoice line it credits
  manual            BOOLEAN NOT NULL DEFAULT FALSE, -- added by hand (the billing engine leaves it alone)
  flag_note         TEXT,                    -- e.g. machine swapped: invoice may need amending; shown until accounts acknowledge
  flag_at           DATETIME,
  flag_ack_at       DATETIME,
  flag_ack_by       VARCHAR(255),
  glide_row_id      VARCHAR(64) UNIQUE,
  deleted_at        DATETIME,
  deleted_by        VARCHAR(255),
  updated_by        VARCHAR(255),
  updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY (due_date),
  KEY (job_id),
  FOREIGN KEY (job_id) REFERENCES rental_jobs (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Payments received against an invoice line (one invoice can be paid in parts).
CREATE TABLE payments (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  line_id       BIGINT UNSIGNED NOT NULL,
  payment_date  DATE,                        -- blank only on Glide payments that had no date
  amount        DECIMAL(12,2) NOT NULL,
  reference     VARCHAR(255),
  remarks       TEXT,
  created_by    VARCHAR(255),
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  deleted_at    DATETIME,
  deleted_by    VARCHAR(255),
  KEY (line_id),
  KEY (payment_date),
  FOREIGN KEY (line_id) REFERENCES invoice_lines (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Net amount, amount paid and stage, as the Invoice lists show them.
CREATE VIEW invoice_status AS
SELECT l.*,
  COALESCE(l.invoiced_amount, 0) - COALESCE(l.cn_amount, 0) AS net_amount,
  DATE_ADD(l.invoice_date, INTERVAL COALESCE(l.payment_term_days, 0) DAY) AS payment_due_date,
  COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.line_id = l.id AND p.deleted_at IS NULL), 0) AS paid_amount,
  CASE
    WHEN NOT l.invoiced THEN 'to_be_invoiced'
    WHEN l.payment_received THEN 'payment_received'
    WHEN DATE_ADD(l.invoice_date, INTERVAL COALESCE(l.payment_term_days, 0) DAY) < CURRENT_DATE THEN 'payment_overdue'
    ELSE 'pending_payment'
  END AS stage
FROM invoice_lines l
WHERE l.deleted_at IS NULL;

CREATE TABLE back_charges (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  job_id          BIGINT UNSIGNED,
  service_call_id BIGINT UNSIGNED,
  client_name     VARCHAR(255),
  machine_unit_id VARCHAR(190),
  sales_remarks   TEXT,
  issued          BOOLEAN NOT NULL DEFAULT FALSE,
  amount          DECIMAL(12,2),
  invoice_no      VARCHAR(255),
  invoice_date    DATE,
  issued_by       VARCHAR(255),
  created_by      VARCHAR(255),
  updated_by      VARCHAR(255),
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME,
  glide_row_id    VARCHAR(64) UNIQUE,
  deleted_at      DATETIME,
  FOREIGN KEY (job_id) REFERENCES rental_jobs (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------- service
CREATE TABLE service_calls (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  job_id          BIGINT UNSIGNED,
  machine_id      BIGINT UNSIGNED,
  reported_at     DATETIME,
  reported_by     VARCHAR(255),
  issue           TEXT,
  category        VARCHAR(255),
  engine_category VARCHAR(255),
  machine_hours   DECIMAL(10,1),
  assigned_to     VARCHAR(255),
  attended_at     DATETIME,
  attended_by     VARCHAR(255),
  closed          BOOLEAN NOT NULL DEFAULT FALSE,
  closed_at       DATETIME,
  closed_by       VARCHAR(255),
  service_remarks TEXT,
  service_report_no VARCHAR(60),
  chargeable      BOOLEAN,
  amount_to_charge DECIMAL(12,2),
  remarks_to_accounts TEXT,
  closed_by_sales BOOLEAN,
  photo_before_url TEXT,
  photo_after_url  TEXT,
  in_house        BOOLEAN NOT NULL DEFAULT FALSE,
  glide_row_id    VARCHAR(64) UNIQUE,
  deleted_at      DATETIME,
  FOREIGN KEY (job_id) REFERENCES rental_jobs (id),
  FOREIGN KEY (machine_id) REFERENCES machines (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Each time someone went to a service call (update-77) or worked on a workshop task (update-86).
-- attended_at / attended_by of the call follow the first visit.
CREATE TABLE service_visits (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  call_id     BIGINT UNSIGNED,            -- either the call
  task_id     BIGINT UNSIGNED,            -- or the workshop task (foreign key below)
  visited_at  DATETIME NOT NULL,
  attended_by VARCHAR(255),
  helpers     TEXT,                       -- JSON list of staff ids
  work_done   TEXT,
  created_by  VARCHAR(255),
  created_at  DATETIME,                   -- NULL: made from the attendance recorded before update-77, never put on timesheets
  updated_at  DATETIME,
  deleted_at  DATETIME,
  KEY service_visits_call (call_id, visited_at),
  FOREIGN KEY (call_id) REFERENCES service_calls (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE service_tasks (               -- workshop to-do and findings (was "Status Service")
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  job_id      BIGINT UNSIGNED,
  machine_id  BIGINT UNSIGNED,
  item        TEXT NOT NULL,
  description TEXT,
  done        BOOLEAN NOT NULL DEFAULT FALSE,
  added_by    VARCHAR(255), added_at DATETIME,
  done_by     VARCHAR(255), done_at  DATETIME,
  helpers     TEXT,                       -- who helped, tasks done before update-86; now on the attendances (service_visits)
  target_date DATE,
  deleted_at  DATETIME,
  FOREIGN KEY (job_id) REFERENCES rental_jobs (id),
  FOREIGN KEY (machine_id) REFERENCES machines (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE service_visits ADD KEY service_visits_task (task_id, visited_at), ADD CONSTRAINT service_visits_task_fk FOREIGN KEY (task_id) REFERENCES service_tasks (id);

-- Progress notes on a workshop task (update-50).
CREATE TABLE service_task_updates (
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

-- One row per inspection report (PM-B-xxxx boom, PM-S-xxxx scissor).
CREATE TABLE inspection_reports (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  report_no       VARCHAR(20) NOT NULL UNIQUE,
  machine_id      BIGINT UNSIGNED,
  client_machine  BOOLEAN NOT NULL DEFAULT FALSE, -- client's own machine: model / serial typed in (update-46)
  client_model    VARCHAR(255),
  client_serial_no VARCHAR(255),
  job_id          BIGINT UNSIGNED,
  machine_type    ENUM('boom_lift','scissor_lift','awp','other') NOT NULL,
  kind            ENUM('pm','pdi','receiving','others') NOT NULL DEFAULT 'pm',
  status          ENUM('draft','completed') NOT NULL DEFAULT 'completed', -- drafts can be resumed (update-44)
  completed_at    DATETIME,
  inspection_type VARCHAR(255),             -- e.g. First Quarterly / Every 250 Hours
  report_date     DATETIME NOT NULL,
  hourmeter       DECIMAL(10,1),
  customer        VARCHAR(255),
  site_location   VARCHAR(255),
  boom_type       VARCHAR(255),
  power_type      VARCHAR(10),              -- DC / RT (boom, scissor), AC / DC (AWP) (update-46)
  category        VARCHAR(255),             -- Claimable / Non-Claimable
  mob_demob       VARCHAR(255),
  pma_expiry      DATE,                     -- as recorded in Glide with the report; app reports use the machine's (update-120)
  general_checks  JSON,                    -- pre-delivery and general YES/NO items
  remarks         TEXT,
  damage_notes    TEXT,                     -- scratch / dents / damage
  inspected_by_email VARCHAR(255),
  inspected_by_name  VARCHAR(255),
  helpers         TEXT,                     -- who helped: JSON list of staff ids (update-77)
  inspected_signature_url MEDIUMTEXT,      -- URL, or a data: URL drawn in the app
  checked_by_name    VARCHAR(255),
  checked_by_date    DATE,
  checked_signature_url MEDIUMTEXT,
  pdf_url         TEXT,
  pdf_file        VARCHAR(255),             -- local copy under storage/app/private
  updated_at      DATETIME,
  glide_row_id    VARCHAR(64),
  deleted_at      DATETIME,
  combined_pm_id  BIGINT UNSIGNED,          -- a PDI made from this PM (update-141)
  KEY (machine_id, report_date),
  KEY (combined_pm_id),
  FOREIGN KEY (machine_id) REFERENCES machines (id),
  FOREIGN KEY (job_id) REFERENCES rental_jobs (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE checklist_answers (
  id        BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  report_id BIGINT UNSIGNED NOT NULL,
  section   VARCHAR(30) NOT NULL,          -- pre_operational / function_test / service_maintenance
  item      VARCHAR(600) NOT NULL,         -- checklist question text (some are long)
  result    ENUM('pass','fail','na'),
  value     TEXT,                          -- free values such as tyre type or battery CCA
  INDEX (report_id, section),
  FOREIGN KEY (report_id) REFERENCES inspection_reports (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE battery_readings (
  id        BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  report_id BIGINT UNSIGNED NOT NULL,
  label     VARCHAR(255),
  voltage   DECIMAL(6,2),
  FOREIGN KEY (report_id) REFERENCES inspection_reports (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE parts_replaced (
  id        BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  report_id BIGINT UNSIGNED NOT NULL,
  part_name VARCHAR(255) NOT NULL,
  FOREIGN KEY (report_id) REFERENCES inspection_reports (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE photos (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  report_id       BIGINT UNSIGNED,
  service_call_id BIGINT UNSIGNED,
  slot            VARCHAR(20),             -- A1..G2 fixed slots, or 'additional'
  title           VARCHAR(255),
  description     TEXT,
  drive_file_id   VARCHAR(80),             -- set by the Google Drive copy
  source_url      TEXT,                    -- Cloudinary compressed copy (migration source)
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (report_id) REFERENCES inspection_reports (id) ON DELETE CASCADE,
  FOREIGN KEY (service_call_id) REFERENCES service_calls (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- App settings, e.g. the Google Drive connection (refresh token stored encrypted by the app).
CREATE TABLE app_settings (
  name       VARCHAR(255) PRIMARY KEY,
  value      TEXT,
  updated_by VARCHAR(255),
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Documents that were stored in Glide, and the Drive file each one became (update-93).
CREATE TABLE glide_files (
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

CREATE TABLE audit_log (
  id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  staff_id   BIGINT UNSIGNED,
  table_name VARCHAR(60) NOT NULL,
  row_id     BIGINT UNSIGNED,
  action     VARCHAR(20) NOT NULL,
  changes    JSON
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------- views
-- Next service due (own fleet only): the last quarterly PM + the months set in Settings > Service (3 at first); hours run since that PM.
INSERT INTO app_settings (name, value, updated_by) VALUES ('pm_months', '3', 'schema');
CREATE VIEW machine_service_due AS
SELECT m.id AS machine_id, m.unit_id,
  lp.report_no AS last_pm_report,
  DATE(lp.report_date) AS last_pm_date,
  DATE(DATE_ADD(lp.report_date, INTERVAL pm.months MONTH)) AS next_pm_due,
  m.current_hourmeter - lp.hourmeter AS hours_since_pm,
  (DATE(DATE_ADD(lp.report_date, INTERVAL pm.months MONTH)) < CURRENT_DATE) AS overdue,
  EXISTS (SELECT 1 FROM rental_jobs j WHERE j.machine_id = m.id AND j.deleted_at IS NULL
          AND j.status = 'confirmed' AND CURRENT_DATE BETWEEN j.start_date AND j.end_date) AS on_rent
FROM machines m
LEFT JOIN (
  SELECT machine_id, report_no, report_date, hourmeter FROM (
    SELECT r.*, ROW_NUMBER() OVER (PARTITION BY machine_id ORDER BY report_date DESC) AS rn
    FROM inspection_reports r
    WHERE r.deleted_at IS NULL AND r.status = 'completed' AND r.inspection_type REGEXP 'quarterly|semi-annually|annually'
  ) x WHERE rn = 1
) lp ON lp.machine_id = m.id
CROSS JOIN (SELECT COALESCE(NULLIF(MAX(CAST(value AS UNSIGNED)), 0), 3) AS months FROM app_settings WHERE name = 'pm_months') pm
WHERE m.ownership = 'own_fleet';  -- cross rent machines: no PM monitoring (update-48)

-- Fleet status for the Home cards.
-- on_rent: a confirmed job covers today. in_service: not on rent and has an open workshop task.
CREATE VIEW machine_status AS
SELECT m.id, m.unit_id, m.model, m.machine_type, m.ownership, m.hidden, m.in_fleet,
  EXISTS (SELECT 1 FROM rental_jobs j WHERE j.machine_id = m.id AND j.deleted_at IS NULL
          AND j.status = 'confirmed' AND CURRENT_DATE BETWEEN j.start_date AND j.end_date) AS on_rent,
  EXISTS (SELECT 1 FROM service_tasks t WHERE t.machine_id = m.id AND t.deleted_at IS NULL AND NOT t.done) AS open_service
FROM machines m;

CREATE VIEW fleet_summary AS
SELECT
  SUM(ownership = 'own_fleet') AS own_fleet,
  SUM(ownership = 'own_fleet' AND on_rent) AS on_rent,
  SUM(ownership = 'own_fleet' AND NOT on_rent AND open_service) AS in_service,
  SUM(ownership = 'own_fleet' AND NOT on_rent AND NOT open_service) AS rental_ready
FROM machine_status WHERE NOT hidden AND in_fleet;

CREATE VIEW today_counts AS
SELECT
  (SELECT COUNT(*) FROM invoice_lines WHERE deleted_at IS NULL AND NOT invoiced AND due_date = CURRENT_DATE) AS invoices_due,
  (SELECT COUNT(*) FROM movements WHERE deleted_at IS NULL AND kind = 'mob' AND status = 'planned' AND planned_date = CURRENT_DATE) AS mobs_today,
  (SELECT COUNT(*) FROM movements WHERE deleted_at IS NULL AND kind = 'demob' AND status = 'planned' AND planned_date = CURRENT_DATE) AS demobs_today;

-- ---------------------------------------------------------------- rules
-- A machine overdue for service cannot be put on a new rental job.
-- The import sets @skip_overdue_check = 1 so historic jobs load.
-- (PM-overdue booking triggers removed in update 32: machines with PM due can be booked, zul 17 Dec)

-- Notifications (update-47).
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

-- ---------------------------------------------------------------- HR (update-64)
-- People sign in with their staff account; hr_profiles holds what HR needs to know about them (App\Hr\Hr makes missing rows).
CREATE TABLE hr_profiles (
  staff_id      BIGINT UNSIGNED PRIMARY KEY,
  in_hr         BOOLEAN NOT NULL DEFAULT TRUE,        -- FALSE: no HR menu, not in HR lists
  needs_timesheet BOOLEAN NOT NULL DEFAULT TRUE,      -- FALSE: does not submit timesheets (update-79)
  emp_no        VARCHAR(30) NOT NULL DEFAULT '',
  short_name    VARCHAR(30),
  role          ENUM('staff','supervisor','admin') NOT NULL DEFAULT 'staff',  -- 'admin' is no longer used (update-81): see view hr_people
  work_type     VARCHAR(30) NOT NULL DEFAULT 'office',
  supervisor_id BIGINT UNSIGNED,                      -- approves this person's requests
  join_date     DATE,
  photo         VARCHAR(160),
  KEY (supervisor_id),
  FOREIGN KEY (staff_id) REFERENCES staff (id) ON DELETE CASCADE,
  FOREIGN KEY (supervisor_id) REFERENCES staff (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Records below block deleting the person (no cascade): attendance, leave and hours must not vanish.
CREATE TABLE hr_attendance (
  id        INT AUTO_INCREMENT PRIMARY KEY,
  user_id   BIGINT UNSIGNED NOT NULL,
  in_at     DATETIME NOT NULL,
  in_photo  VARCHAR(160) NOT NULL,
  out_at    DATETIME,
  out_photo VARCHAR(160),
  KEY (user_id, in_at),
  FOREIGN KEY (user_id) REFERENCES staff (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The office attendance clock (update-152): each uploaded Timecard Report, and the first and last punch per person and day.
CREATE TABLE hr_clock_uploads (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  file_name   VARCHAR(200) NOT NULL,
  file        VARCHAR(160),
  uploaded_by VARCHAR(255) NOT NULL,
  uploaded_at DATETIME NOT NULL,
  from_date   DATE NOT NULL,
  to_date     DATE NOT NULL,
  result      TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE hr_clock_days (
  user_id   BIGINT UNSIGNED NOT NULL,
  work_date DATE NOT NULL,
  in_time   TIME,
  out_time  TIME,
  upload_id INT NOT NULL,
  PRIMARY KEY (user_id, work_date),
  FOREIGN KEY (user_id) REFERENCES staff (id),
  FOREIGN KEY (upload_id) REFERENCES hr_clock_uploads (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE hr_leaves (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  user_id       BIGINT UNSIGNED NOT NULL,
  type          ENUM('annual','compassionate','exam','maternity','nonpay','emergency','medical','hospitalization') NOT NULL,
  start_date    DATE NOT NULL,
  end_date      DATE NOT NULL,
  days          DECIMAL(4,1) NOT NULL,
  remarks       VARCHAR(255) NOT NULL DEFAULT '',
  address       VARCHAR(255) NOT NULL DEFAULT '',
  attachment    VARCHAR(160),
  status        ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
  approver_id   BIGINT UNSIGNED,
  decision_note VARCHAR(255),
  decided_at    DATETIME,
  KEY (user_id, start_date),
  KEY (status),
  FOREIGN KEY (user_id) REFERENCES staff (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE hr_timeoffs (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  user_id       BIGINT UNSIGNED NOT NULL,
  off_date      DATE NOT NULL,
  start_time    TIME NOT NULL,
  end_time      TIME NOT NULL,
  hours         DECIMAL(4,2) NOT NULL,
  remarks       VARCHAR(255) NOT NULL DEFAULT '',
  status        ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
  approver_id   BIGINT UNSIGNED,
  decision_note VARCHAR(255),
  decided_at    DATETIME,
  KEY (user_id, off_date),
  KEY (status),
  FOREIGN KEY (user_id) REFERENCES staff (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE hr_timesheets (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  user_id       BIGINT UNSIGNED NOT NULL,
  work_date     DATE NOT NULL,
  hours         DECIMAL(4,2) NOT NULL DEFAULT 0,
  notes         VARCHAR(255) NOT NULL DEFAULT '',
  status        ENUM('draft','pending','approved','rejected') NOT NULL DEFAULT 'pending',
  approver_id   BIGINT UNSIGNED,
  decision_note VARCHAR(255),
  decided_at    DATETIME,
  late_on       DATE,                                 -- the day it was created, when created more than 3 days late
  UNIQUE KEY one_per_day (user_id, work_date),
  KEY (status),
  FOREIGN KEY (user_id) REFERENCES staff (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE hr_timesheet_items (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  ts_id       INT NOT NULL,
  activity    VARCHAR(80) NOT NULL,
  loc         ENUM('in_house','on_site'),
  issue_no    VARCHAR(60) NOT NULL DEFAULT '',
  site        VARCHAR(80) NOT NULL,
  site_detail VARCHAR(120) NOT NULL DEFAULT '',
  owner_name  VARCHAR(80) NOT NULL,
  machine_id  VARCHAR(80) NOT NULL,                   -- as typed; the form suggests Fleet unit IDs
  hours       DECIMAL(4,2) NOT NULL,
  description VARCHAR(500) NOT NULL,
  needs_review BOOLEAN NOT NULL DEFAULT FALSE,        -- added from service work and not opened by the person yet (update-77)
  KEY (ts_id),
  FOREIGN KEY (ts_id) REFERENCES hr_timesheets (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Supervisors' reject comments, shown until the day is approved (closed_at). By person and day: a timesheet left without activities is deleted (update-153).
CREATE TABLE hr_timesheet_rejects (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  user_id     BIGINT UNSIGNED NOT NULL,
  work_date   DATE NOT NULL,
  note        VARCHAR(255) NOT NULL,
  rejected_by VARCHAR(255) NOT NULL,
  rejected_at DATETIME NOT NULL,
  closed_at   DATETIME,
  KEY (user_id, work_date),
  FOREIGN KEY (user_id) REFERENCES staff (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per person and piece of service work put on a timesheet, so nothing is added twice (update-77).
CREATE TABLE hr_auto_entries (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  source     ENUM('report','visit','task') NOT NULL,  -- 'visit' = service_visits; 'task' is no longer used (update-86)
  source_id  BIGINT UNSIGNED NOT NULL,
  user_id    BIGINT UNSIGNED NOT NULL,
  work_date  DATE NOT NULL,
  item_id    INT,                         -- the timesheet activity (it may since have been removed by the person)
  held       BOOLEAN NOT NULL DEFAULT FALSE,  -- the day could not take it (sent, approved, locked, leave, late): waiting for the person
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY one_each (source, source_id, user_id),
  KEY (user_id, work_date),
  FOREIGN KEY (user_id) REFERENCES staff (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- HR's own figures for one person and year; NULL = worked out automatically.
CREATE TABLE hr_leave_years (
  user_id     BIGINT UNSIGNED NOT NULL,
  year        SMALLINT NOT NULL,
  entitled    DECIMAL(5,1),
  accumulated DECIMAL(5,1),
  prev        DECIMAL(5,1),
  note        VARCHAR(200) NOT NULL DEFAULT '',
  updated_by  BIGINT UNSIGNED,
  updated_at  DATETIME,
  PRIMARY KEY (user_id, year),
  FOREIGN KEY (user_id) REFERENCES staff (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE hr_worktypes (
  code  VARCHAR(30) PRIMARY KEY,
  label VARCHAR(60) NOT NULL,
  sort  INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE hr_worktime_days (
  work_type    VARCHAR(30) NOT NULL,
  dow          TINYINT NOT NULL,                      -- 1 = Monday ... 7 = Sunday
  is_work      BOOLEAN NOT NULL DEFAULT TRUE,
  start_time   TIME NOT NULL,
  end_time     TIME NOT NULL,
  break_min    INT NOT NULL DEFAULT 0,
  normal_hours DECIMAL(4,2) NOT NULL,
  PRIMARY KEY (work_type, dow)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE hr_holidays (
  hdate DATE PRIMARY KEY,
  name  VARCHAR(120) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE hr_ts_options (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  kind       ENUM('activity','site','owner') NOT NULL,
  label      VARCHAR(80) NOT NULL,
  sort       INT NOT NULL DEFAULT 0,
  ask_detail BOOLEAN NOT NULL DEFAULT FALSE,
  UNIQUE KEY one_label (kind, label)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE hr_month_locks (
  ym        CHAR(7) PRIMARY KEY,
  locked_by BIGINT UNSIGNED NOT NULL,
  locked_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE hr_audit_log (
  id        INT AUTO_INCREMENT PRIMARY KEY,
  at        DATETIME NOT NULL,
  actor_id  BIGINT UNSIGNED NOT NULL,
  action    VARCHAR(40) NOT NULL,
  target    VARCHAR(40) NOT NULL,
  target_id BIGINT,
  detail    VARCHAR(500) NOT NULL DEFAULT '',
  KEY (at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per person known to HR: Rental Track account + HR profile.
-- HR admins are the people with Edit on the HR Admin access level (update-81); hr_profiles.role only says staff or supervisor.
CREATE VIEW hr_people AS
SELECT s.id, p.emp_no, s.name AS full_name, p.short_name, COALESCE(p.short_name, s.name) AS name, s.email, s.phone,
  CASE WHEN COALESCE(a.level, d.level) = 'edit' THEN 'admin' WHEN p.role = 'staff' THEN 'staff' ELSE 'supervisor' END COLLATE utf8mb4_unicode_ci AS role,
  COALESCE(a.level, d.level, 'none') AS hr_admin,
  p.work_type, p.supervisor_id, p.join_date, p.photo, p.in_hr, p.needs_timesheet, s.active AS can_sign_in, (s.active AND p.in_hr) AS active
FROM staff s JOIN hr_profiles p ON p.staff_id = s.id
LEFT JOIN staff_access a ON a.staff_id = s.id AND a.module = 'hr_admin'
LEFT JOIN role_defaults d ON d.role = s.role AND d.module = 'hr_admin';

-- Starting settings of the HR section
INSERT INTO hr_worktypes (code, label, sort) VALUES
  ('office','Office',1),
  ('workshop','Workshop',2);
INSERT INTO hr_worktime_days (work_type, dow, is_work, start_time, end_time, break_min, normal_hours) VALUES
  ('office',1,1,'08:30:00','17:30:00',60,8.00),
  ('office',2,1,'08:30:00','17:30:00',60,8.00),
  ('office',3,1,'08:30:00','17:30:00',60,8.00),
  ('office',4,1,'08:30:00','17:30:00',60,8.00),
  ('office',5,1,'08:30:00','17:30:00',60,8.00),
  ('office',6,0,'08:30:00','17:30:00',60,0.00),
  ('office',7,0,'08:30:00','17:30:00',60,0.00),
  ('workshop',1,1,'08:30:00','17:30:00',60,8.00),
  ('workshop',2,1,'08:30:00','17:30:00',60,8.00),
  ('workshop',3,1,'08:30:00','17:30:00',60,8.00),
  ('workshop',4,1,'08:30:00','17:30:00',60,8.00),
  ('workshop',5,1,'08:30:00','17:30:00',60,8.00),
  ('workshop',6,1,'08:30:00','12:30:00',0,4.00),
  ('workshop',7,0,'08:00:00','17:00:00',60,0.00);
INSERT INTO hr_ts_options (id, kind, label, sort, ask_detail) VALUES
  (1,'activity','Service / PDI',1,0),
  (2,'activity','Inspection / Repair / Troubleshoot',2,0),
  (3,'activity','Cleaning / Painting',3,0),
  (4,'activity','Mob / Demob',4,0),
  (5,'activity','PMA',5,0),
  (6,'activity','Training',6,0),
  (7,'activity','Travelling',7,0),
  (8,'activity','In-House Training',8,0),
  (9,'activity','Stand-by(local)',9,0),
  (10,'activity','Stand-by(o/station)',10,0),
  (11,'activity','Parts Delivery',11,0),
  (12,'activity','Housekeeping',12,0),
  (13,'activity','Misc',13,0),
  (14,'site','iParc',1,0),
  (15,'site','BK',2,0),
  (16,'site','MMHE',3,0),
  (17,'site','Site (local)',4,1),
  (18,'site','Site (o/station)',5,1),
  (19,'owner','Own',1,0),
  (20,'owner','Client',2,0),
  (21,'owner','XRent',3,0),
  (22,'owner','NA',4,0);
