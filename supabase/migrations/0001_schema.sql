-- Rental Track: core schema (Phase 1)
-- Replaces the Glide "Rental Track" and "Service Application" apps.
-- Every imported row keeps its Glide row id in glide_row_id for tracing.
-- Soft deletes: Glide's Delete / Delete By / Delete Date become deleted_at / deleted_by.

create extension if not exists pgcrypto;

-- ---------------------------------------------------------------- enums
create type machine_type      as enum ('boom_lift', 'scissor_lift', 'other');
create type ownership_type    as enum ('own_fleet', 'cross_rent');
create type rental_type       as enum ('daily', 'weekly', 'monthly');
create type transport_mode    as enum ('delivery', 'self_collect');
create type movement_kind     as enum ('mob', 'demob', 'location_transfer');
create type movement_status   as enum ('planned', 'done', 'cancelled');
create type job_status        as enum ('tentative', 'confirmed', 'cancelled');
create type staff_role        as enum ('admin', 'sales', 'accounts', 'logistics', 'service', 'view_only');
create type app_module        as enum ('rental', 'move', 'service', 'accounts', 'back_charge', 'master', 'reports');
create type access_level      as enum ('none', 'view', 'edit');
create type report_kind       as enum ('pm', 'pdi', 'receiving', 'others');
create type check_result      as enum ('pass', 'fail', 'na');
create type billing_anchor    as enum ('start_date', 'month_end');

-- ---------------------------------------------------------------- people and access
create table staff (
  id            uuid primary key default gen_random_uuid(),
  auth_user_id  uuid unique references auth.users (id) on delete set null,
  name          text not null,
  email         text unique,
  phone         text,
  role          staff_role not null default 'view_only',
  supervisor    text,
  active        boolean not null default true,
  signature_url text,
  glide_row_id  text unique,
  created_at    timestamptz not null default now()
);

-- Per-module access. A role fills in defaults (see role_defaults); admins can override per module.
create table staff_access (
  staff_id uuid not null references staff (id) on delete cascade,
  module   app_module not null,
  level    access_level not null,
  primary key (staff_id, module)
);

create table role_defaults (
  role   staff_role not null,
  module app_module not null,
  level  access_level not null,
  primary key (role, module)
);

insert into role_defaults (role, module, level) values
  ('admin','rental','edit'),('admin','move','edit'),('admin','service','edit'),('admin','accounts','edit'),('admin','back_charge','edit'),('admin','master','edit'),('admin','reports','edit'),
  ('sales','rental','edit'),('sales','move','view'),('sales','service','view'),('sales','accounts','view'),('sales','back_charge','edit'),('sales','master','view'),('sales','reports','view'),
  ('accounts','rental','view'),('accounts','move','view'),('accounts','service','view'),('accounts','accounts','edit'),('accounts','back_charge','edit'),('accounts','master','view'),('accounts','reports','view'),
  ('logistics','rental','view'),('logistics','move','edit'),('logistics','service','view'),('logistics','accounts','none'),('logistics','back_charge','none'),('logistics','master','view'),('logistics','reports','none'),
  ('service','rental','view'),('service','move','view'),('service','service','edit'),('service','accounts','none'),('service','back_charge','view'),('service','master','view'),('service','reports','none'),
  ('view_only','rental','view'),('view_only','move','view'),('view_only','service','view'),('view_only','accounts','none'),('view_only','back_charge','none'),('view_only','master','none'),('view_only','reports','none');

-- Effective access for the signed-in user: override if set, else the role default.
create or replace function my_access(m app_module) returns access_level
language sql stable security definer set search_path = public as $$
  select coalesce(
    (select a.level from staff s join staff_access a on a.staff_id = s.id
      where s.auth_user_id = auth.uid() and s.active and a.module = m),
    (select d.level from staff s join role_defaults d on d.role = s.role
      where s.auth_user_id = auth.uid() and s.active and d.module = m),
    'none'::access_level)
$$;

create or replace function can_view(m app_module) returns boolean
language sql stable as $$ select my_access(m) in ('view', 'edit') $$;

create or replace function can_edit(m app_module) returns boolean
language sql stable as $$ select my_access(m) = 'edit' $$;

-- ---------------------------------------------------------------- master data
create table depots (
  id   uuid primary key default gen_random_uuid(),
  name text not null unique
);
insert into depots (name) values ('Bukit Kemuning'), ('i-Parc');

create table clients (
  id            uuid primary key default gen_random_uuid(),
  name          text not null,
  customer_type text,                 -- e.g. End User, Cross Rented
  pic_name      text,
  phone         text,
  email         text,
  address_line1 text,
  address_line2 text,
  city          text,
  postcode      text,
  state         text,
  full_address  text,
  sales_pic     text,
  notes         text,
  payment_term_days int,
  glide_row_id  text unique,
  deleted_at    timestamptz,
  deleted_by    text
);

create table machines (
  id               uuid primary key default gen_random_uuid(),
  unit_id          text not null unique,     -- e.g. EB48-45E
  model            text,                     -- e.g. Z-45/25J DC
  serial_no        text,
  machine_type     machine_type not null default 'other',
  boom_type        text,                     -- IC / DC (boom lifts)
  ownership        ownership_type not null default 'own_fleet',
  depot_id         uuid references depots (id),
  engine_model     text,
  manufacture_year int,
  own_date         date,
  pma_no           text,
  pma_expiry       date,
  pma_certificate_url text,
  pma_renewal_status  text,
  pma_renewal_submitted date,
  mmhe_epass       text,
  operator_manual_url text,
  parts_manual_url    text,
  service_manual_url  text,
  hidden           boolean not null default false,
  current_hourmeter numeric,               -- latest reading from any report or movement
  glide_row_id     text unique,
  created_at       timestamptz not null default now()
);

create table rate_card (
  id            uuid primary key default gen_random_uuid(),
  model         text not null,
  machine_type  machine_type,
  ownership     ownership_type not null default 'own_fleet',
  monthly_rate  numeric(12,2),
  monthly_cross_rent numeric(12,2),
  weekly_rate   numeric(12,2),
  weekly_cross_rent  numeric(12,2),
  daily_rate    numeric(12,2),
  daily_cross_rent   numeric(12,2)
);

create table drivers (
  id           uuid primary key default gen_random_uuid(),
  name         text not null,
  ic_number    text,
  phone        text,
  plate_no     text,
  company      text,
  notes        text,
  glide_row_id text unique,
  deleted_at   timestamptz
);

create table vehicles (
  id           uuid primary key default gen_random_uuid(),
  plate_no     text not null,
  vehicle_type text,
  tonne        numeric,
  dimension    text,
  image_urls   text[],
  glide_row_id text unique,
  deleted_at   timestamptz
);

-- ---------------------------------------------------------------- rental jobs
create table rental_jobs (
  id               uuid primary key default gen_random_uuid(),
  machine_id       uuid references machines (id),
  client_id        uuid references clients (id),
  sales_pic        text,
  status           job_status not null default 'tentative',
  start_date       date not null,
  end_date         date not null,
  mob_date         date,
  demob_date       date,
  rental_type      rental_type not null,
  rate             numeric(12,2) not null,
  billing_anchor   billing_anchor not null default 'start_date',
  batch_daily_billing boolean not null default false,  -- one invoice line per job instead of per day
  payment_term_days int,
  transport        transport_mode,
  transport_charge numeric(12,2) default 0,
  site_name        text,
  site_address     text,
  address_line1    text, address_line2 text, city text, postcode text, state text,
  site_lat         double precision,
  site_lng         double precision,
  site_pic_name    text,
  site_pic_phone   text,
  remarks          text,
  mmhe_project     text,
  last_alert_date  date,                   -- last billing line created (was "Recent Alert Invoice")
  created_by       text,
  created_at       timestamptz not null default now(),
  updated_by       text,
  updated_at       timestamptz not null default now(),
  glide_row_id     text unique,
  deleted_at       timestamptz,
  deleted_by       text,
  check (end_date >= start_date)
);
create index on rental_jobs (machine_id, start_date);
create index on rental_jobs (client_id);

create table job_remarks (
  id           uuid primary key default gen_random_uuid(),
  job_id       uuid not null references rental_jobs (id) on delete cascade,
  author       text,
  body         text not null,
  created_at   timestamptz not null default now(),
  deleted_at   timestamptz
);

create table movements (
  id           uuid primary key default gen_random_uuid(),
  job_id       uuid references rental_jobs (id) on delete cascade,
  machine_id   uuid references machines (id),
  kind         movement_kind not null,
  status       movement_status not null default 'planned',
  planned_date date,
  done_at      timestamptz,
  done_by      text,
  transport    transport_mode,
  driver_id    uuid references drivers (id),
  vehicle_id   uuid references vehicles (id),
  pickup_time  text,
  from_location text,
  to_location  text,
  hourmeter    numeric,
  glide_row_id text,
  deleted_at   timestamptz
);
create index on movements (planned_date);

create table mmhe_paperwork (
  id            uuid primary key default gen_random_uuid(),
  job_id        uuid references rental_jobs (id) on delete cascade,
  project_name  text,
  running_no    text,
  issue_note    boolean, issue_note_no text,
  soc_wdr_submitted boolean, soc_wdr_approved boolean, soc_wdr_no text,
  so_issued     boolean, so_no text,
  cpc_submitted boolean,
  glide_row_id  text unique
);

-- ---------------------------------------------------------------- accounts
create table invoice_lines (
  id                uuid primary key default gen_random_uuid(),
  job_id            uuid references rental_jobs (id),
  machine_unit_id   text,                  -- kept as text: some historic lines have no job
  client_name       text,
  period_start      date,
  period_end        date,
  due_date          date not null,         -- "Invoice Due Date"
  rental_type       rental_type,
  rate              numeric(12,2),
  amount_to_invoice numeric(12,2),         -- calculated by the billing rules
  invoiced          boolean not null default false,
  invoice_no        text,
  invoice_date      date,
  invoiced_amount   numeric(12,2),
  invoiced_by       text,
  payment_term_days int,
  payment_received  boolean not null default false,
  payment_date      date,
  payment_received_by text,
  payment_remarks   text,
  cn_issued         boolean not null default false,
  cn_amount         numeric(12,2),
  cn_no             text,
  cn_date           date,
  remarks           text,
  glide_row_id      text unique,
  deleted_at        timestamptz,
  deleted_by        text,
  updated_by        text,
  updated_at        timestamptz not null default now()
);
create index on invoice_lines (due_date);
create index on invoice_lines (job_id);

-- Net amount and stage, as the four Invoice lists show them.
create view invoice_status as
select l.*,
  coalesce(l.invoiced_amount, 0) - coalesce(l.cn_amount, 0) as net_amount,
  (l.invoice_date + coalesce(l.payment_term_days, 0)) as payment_due_date,
  case
    when not l.invoiced then 'to_be_invoiced'
    when l.payment_received then 'payment_received'
    when (l.invoice_date + coalesce(l.payment_term_days, 0)) < current_date then 'payment_overdue'
    else 'pending_payment'
  end as stage
from invoice_lines l
where l.deleted_at is null;

create table back_charges (
  id            uuid primary key default gen_random_uuid(),
  job_id        uuid references rental_jobs (id),
  service_call_id uuid,
  client_name   text,
  machine_unit_id text,
  sales_remarks text,
  issued        boolean not null default false,
  amount        numeric(12,2),
  invoice_no    text,
  invoice_date  date,
  issued_by     text,
  created_at    timestamptz not null default now(),
  glide_row_id  text unique,
  deleted_at    timestamptz
);

-- ---------------------------------------------------------------- service
create table service_calls (
  id              uuid primary key default gen_random_uuid(),
  job_id          uuid references rental_jobs (id),
  machine_id      uuid references machines (id),
  reported_at     timestamptz,
  reported_by     text,
  issue           text,
  category        text,
  engine_category text,
  machine_hours   numeric,
  assigned_to     text,
  attended_at     timestamptz,
  attended_by     text,
  closed          boolean not null default false,
  closed_at       timestamptz,
  closed_by       text,
  service_remarks text,
  service_report_no text,
  chargeable      boolean,
  amount_to_charge numeric(12,2),
  remarks_to_accounts text,
  closed_by_sales boolean,
  photo_before_url text,
  photo_after_url  text,
  in_house        boolean not null default false,
  glide_row_id    text unique,
  deleted_at      timestamptz
);

create table service_tasks (               -- workshop to-do and findings (was "Status Service")
  id            uuid primary key default gen_random_uuid(),
  job_id        uuid references rental_jobs (id),
  machine_id    uuid references machines (id),
  item          text not null,
  description   text,
  done          boolean not null default false,
  added_by      text, added_at timestamptz,
  done_by       text, done_at  timestamptz,
  target_date   date,
  deleted_at    timestamptz
);

-- One row per inspection report (PM-B-xxxx boom, PM-S-xxxx scissor).
create table inspection_reports (
  id              uuid primary key default gen_random_uuid(),
  report_no       text not null unique,
  machine_id      uuid references machines (id),
  job_id          uuid references rental_jobs (id),
  machine_type    machine_type not null,
  kind            report_kind not null default 'pm',
  inspection_type text,                  -- e.g. First Quarterly / Every 250 Hours
  report_date     timestamptz not null,
  hourmeter       numeric,
  customer        text,
  site_location   text,
  boom_type       text,
  category        text,                  -- Claimable / Non-Claimable
  mob_demob       text,
  general_checks  jsonb,                 -- pre-delivery and general YES/NO items
  remarks         text,
  inspected_by_email text,
  inspected_by_name  text,
  inspected_signature_url text,
  checked_by_name    text,
  checked_signature_url text,
  pdf_url         text,
  glide_row_id    text,
  deleted_at      timestamptz
);
create index on inspection_reports (machine_id, report_date desc);

create table checklist_answers (
  report_id uuid not null references inspection_reports (id) on delete cascade,
  section   text not null,               -- pre_operational / function_test / service_maintenance
  item      text not null,
  result    check_result,
  value     text,                        -- free values such as tyre type or battery CCA
  primary key (report_id, section, item)
);

create table battery_readings (
  id        uuid primary key default gen_random_uuid(),
  report_id uuid not null references inspection_reports (id) on delete cascade,
  label     text,
  voltage   numeric
);

create table parts_replaced (
  id        uuid primary key default gen_random_uuid(),
  report_id uuid not null references inspection_reports (id) on delete cascade,
  part_name text not null
);

create table photos (
  id            uuid primary key default gen_random_uuid(),
  report_id     uuid references inspection_reports (id) on delete cascade,
  service_call_id uuid references service_calls (id) on delete cascade,
  slot          text,                    -- A1..G2 fixed slots, or 'additional'
  title         text,
  description   text,
  drive_file_id text,                    -- set by the Drive copy
  source_url    text,                    -- Cloudinary compressed copy (migration source)
  created_at    timestamptz not null default now()
);

-- Next service due: 3 months after the last quarterly PM; hours since that PM.
create view machine_service_due as
with last_pm as (
  select distinct on (machine_id) machine_id, report_date, hourmeter, report_no
  from inspection_reports
  where deleted_at is null and inspection_type ~* '(quarterly|semi-annually|annually)'
  order by machine_id, report_date desc
)
select m.id as machine_id, m.unit_id,
  lp.report_no as last_pm_report,
  lp.report_date::date as last_pm_date,
  (lp.report_date + interval '3 months')::date as next_pm_due,
  m.current_hourmeter - lp.hourmeter as hours_since_pm,
  (lp.report_date + interval '3 months')::date < current_date as overdue,
  exists (select 1 from rental_jobs j where j.machine_id = m.id and j.deleted_at is null
          and j.status = 'confirmed' and current_date between j.start_date and j.end_date) as on_rent
from machines m left join last_pm lp on lp.machine_id = m.id;

-- ---------------------------------------------------------------- audit
create table audit_log (
  id         bigserial primary key,
  at         timestamptz not null default now(),
  actor      uuid,
  table_name text not null,
  row_id     uuid,
  action     text not null,
  changes    jsonb
);

-- ---------------------------------------------------------------- row level security
alter table staff            enable row level security;
alter table staff_access     enable row level security;
alter table clients          enable row level security;
alter table machines         enable row level security;
alter table rate_card        enable row level security;
alter table drivers          enable row level security;
alter table vehicles         enable row level security;
alter table rental_jobs      enable row level security;
alter table job_remarks      enable row level security;
alter table movements        enable row level security;
alter table mmhe_paperwork   enable row level security;
alter table invoice_lines    enable row level security;
alter table back_charges     enable row level security;
alter table service_calls    enable row level security;
alter table service_tasks    enable row level security;
alter table inspection_reports enable row level security;
alter table checklist_answers enable row level security;
alter table battery_readings enable row level security;
alter table parts_replaced   enable row level security;
alter table photos           enable row level security;

-- Helper to create the read and write policies for one table and module.
create or replace function _module_policies(tbl text, m app_module) returns void
language plpgsql as $$
begin
  execute format('create policy %I on %I for select using (can_view(%L))', tbl || '_read', tbl, m);
  execute format('create policy %I on %I for all using (can_edit(%L)) with check (can_edit(%L))', tbl || '_write', tbl, m, m);
end $$;

select _module_policies('clients', 'master');
select _module_policies('machines', 'master');
select _module_policies('rate_card', 'master');
select _module_policies('drivers', 'master');
select _module_policies('vehicles', 'master');
select _module_policies('rental_jobs', 'rental');
select _module_policies('job_remarks', 'rental');
select _module_policies('mmhe_paperwork', 'rental');
select _module_policies('movements', 'move');
select _module_policies('invoice_lines', 'accounts');
select _module_policies('back_charges', 'back_charge');
select _module_policies('service_calls', 'service');
select _module_policies('service_tasks', 'service');
select _module_policies('inspection_reports', 'service');
select _module_policies('checklist_answers', 'service');
select _module_policies('battery_readings', 'service');
select _module_policies('parts_replaced', 'service');
select _module_policies('photos', 'service');
drop function _module_policies(text, app_module);

-- Everyone signed in reads the machine list (needed to pick machines and show status).
create policy machines_read_all on machines for select using (auth.uid() is not null);

-- Staff: everyone reads the directory; only admins (master edit) change it.
create policy staff_read on staff for select using (auth.uid() is not null);
create policy staff_write on staff for all using (can_edit('master')) with check (can_edit('master'));
create policy staff_access_read on staff_access for select using (auth.uid() is not null);
create policy staff_access_write on staff_access for all
  using (exists (select 1 from staff s where s.auth_user_id = auth.uid() and s.role = 'admin'))
  with check (exists (select 1 from staff s where s.auth_user_id = auth.uid() and s.role = 'admin'));

-- A machine overdue for service cannot be put on a new rental job.
create or replace function block_overdue_machine() returns trigger
language plpgsql as $$
begin
  if (tg_op = 'INSERT' or new.machine_id is distinct from old.machine_id)
     and exists (select 1 from machine_service_due d where d.machine_id = new.machine_id and d.overdue) then
    raise exception 'Machine is overdue for service and cannot be booked until it is serviced';
  end if;
  return new;
end $$;

create trigger rental_jobs_block_overdue
  before insert or update of machine_id on rental_jobs
  for each row execute function block_overdue_machine();
