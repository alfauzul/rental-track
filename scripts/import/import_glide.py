"""Import the Glide spreadsheets into the Rental Track database.

Usage:
    python -I import_glide.py --rental "Rental Tracking v3.xlsx" --service "Service Apps.xlsx" \
        --db "mysql://user:password@localhost:3306/rental_track" [--report import_report.md]

Run it once against an empty MySQL/MariaDB database created from database/schema.sql.
It is safe to re-run on an empty database only: it does not merge into existing rows.
Rows deleted in Glide (Delete column set) are imported with deleted_at, so history is kept.
The overdue-service check is skipped during the import (historic jobs predate it) via @skip_overdue_check.
"""

import argparse
import datetime as dt
import re
from collections import Counter, defaultdict

import json
from urllib.parse import urlparse, unquote

import openpyxl
import pymysql

EXCEL_EPOCH = dt.datetime(1899, 12, 30)


# ---------------------------------------------------------------- reading helpers
def sheet(wb, name):
    rows = list(wb[name].iter_rows(values_only=True))
    if not rows:
        return []
    header = [str(h).strip() if h is not None else None for h in rows[0]]
    out = []
    for r in rows[1:]:
        if not any(v not in (None, "") for v in r):
            continue
        rec = {}
        for h, v in zip(header, r):
            if h and h not in rec:  # first column wins when a header repeats
                rec[h] = v
        out.append(rec)
    return out


def s(v):
    if v is None:
        return None
    if isinstance(v, float) and v.is_integer():
        v = int(v)  # Sheets stores codes like postcodes as numbers: 47301.0 -> "47301"
    v = str(v).strip()
    return v or None


def b(v):
    if isinstance(v, bool):
        return v
    if v is None:
        return False
    return str(v).strip().lower() in ("true", "yes", "1", "y")


def num(v):
    if v is None or v == "":
        return None
    if isinstance(v, (int, float)):
        return float(v)
    if isinstance(v, dt.datetime):  # hourmeter typed into a date-formatted cell
        return round((v - EXCEL_EPOCH).total_seconds() / 86400, 2)
    try:
        return float(str(v).replace(",", "").replace("RM", "").strip())
    except ValueError:
        return None


def ts(v):
    if isinstance(v, dt.datetime):
        return v if v.year > 1901 else None
    if isinstance(v, dt.date):
        return dt.datetime(v.year, v.month, v.day)
    if isinstance(v, str) and re.match(r"\d{4}-\d{2}-\d{2}", v):
        try:
            return dt.datetime.fromisoformat(v.replace("Z", "+00:00")).replace(tzinfo=None)
        except ValueError:
            return None
    return None


def d(v):
    t = ts(v)
    return t.date() if t else None


def deleted(rec):
    return ts(rec.get("Delete Date")) or (dt.datetime(1970, 1, 1) if s(rec.get("Delete")) == "Delete" else None)


def rental_type(v):
    v = (s(v) or "").lower()
    if v.startswith("month"):
        return "monthly"
    if v.startswith("week"):
        return "weekly"
    if v.startswith("da"):
        return "daily"
    return None


def transport(v):
    v = (s(v) or "").lower()
    if "self" in v:
        return "self_collect"
    if "deliver" in v:
        return "delivery"
    return None


def machine_type(v):
    v = (s(v) or "").lower()
    if "boom" in v:
        return "boom_lift"
    if "scissor" in v:
        return "scissor_lift"
    return "other"


def report_kind(v):
    v = (s(v) or "").lower()
    if "pre-delivery" in v:
        return "pdi"
    if "receiving" in v:
        return "receiving"
    if "preventive" in v:
        return "pm"
    return "others"


CHECK = {"✓": "pass", "✔": "pass", "✕": "fail", "x": "fail", "X": "fail", "NA": "na"}


# ---------------------------------------------------------------- import
class Importer:
    def __init__(self, conn):
        self.conn = conn
        self.report = []
        self.counts = Counter()
        self.warn = Counter()
        self.ids = defaultdict(dict)  # table -> key -> uuid

    def insert(self, table, rows, key=None):
        """Insert dict rows; remember uuid by `key` column value. Returns number inserted."""
        if not rows:
            return 0
        cols = list(rows[0].keys())
        sql = f"insert into {table} ({', '.join(cols)}) values ({', '.join(['%s'] * len(cols))})"
        with self.conn.cursor() as cur:
            for r in rows:
                cur.execute(sql, [r[c] for c in cols])
                new_id = cur.lastrowid
                if key and r.get(key) is not None:
                    self.ids[table][r[key]] = new_id
        self.counts[table] += len(rows)
        return len(rows)

    # ------------------------------------------------ master data
    def staff(self, rental_users, service_users):
        seen = {}
        for src in (rental_users, service_users):
            for u in src:
                email = (s(u.get("Email")) or "").lower()
                if not email or email in seen:
                    continue
                level = s(u.get("Admin Level")) or ""
                cat = (s(u.get("Category")) or "").lower()
                role = "admin" if "admin" in level.lower() else {
                    "sales": "sales", "service": "service", "accounts": "accounts", "logistics": "logistics"
                }.get(cat, "view_only")
                seen[email] = dict(
                    name=s(u.get("Name")) or email, email=email, phone=s(u.get("Mobile")), role=role,
                    supervisor=s(u.get("Supervisor")), active=s(u.get("Active")) != "Not Active",
                    signature_url=s(u.get("Signature")), glide_row_id=s(u.get("🔒 Row ID")),
                )
        rows = list(seen.values())
        # glide_row_id is unique; service-app users have their own ids, keep the first
        used = set()
        for r in rows:
            if r["glide_row_id"] in used:
                r["glide_row_id"] = None
            used.add(r["glide_row_id"])
        self.insert("staff", rows, key="email")

    def clients(self, recs):
        rows = []
        for c in recs:
            name = s(c.get("Client"))
            if not name:
                continue
            rows.append(dict(
                name=name, customer_type=s(c.get("Customer Type")), pic_name=s(c.get("Name PIC")),
                phone=s(c.get("Phone Number")), email=s(c.get("Email")), address_line1=s(c.get("Address Line 1")),
                address_line2=s(c.get("Address Line 2")), city=s(c.get("City")), postcode=s(c.get("Postcode")),
                state=s(c.get("State")), full_address=s(c.get("Full Address")), sales_pic=s(c.get("Sales PIC")),
                notes=s(c.get("Notes")) or s(c.get("Remarks")), glide_row_id=s(c.get("🔒 Row ID")),
                deleted_at=deleted(c), deleted_by=s(c.get("Delete By")),
            ))
        self.insert("clients", rows, key="glide_row_id")
        self.client_by_name = {r["name"].upper(): self.ids["clients"][r["glide_row_id"]] for r in rows if r["glide_row_id"]}

    def machines(self, fleet, cross, service_fleet):
        depots = {}
        with self.conn.cursor() as cur:
            cur.execute("select name, id from depots")
            depots = dict(cur.fetchall())
        by_unit = {}
        for src, own in ((fleet, "own_fleet"), (cross, "cross_rent"), (service_fleet, None)):
            for m in src:
                unit = s(m.get("Equipment ID"))
                if not unit or unit in by_unit:
                    continue
                col = (s(m.get("Ownership")) or "").lower()
                ownership = "cross_rent" if "cross" in col else (own or "own_fleet")
                by_unit[unit] = dict(
                    unit_id=unit, model=s(m.get("Model No")), serial_no=s(m.get("Serial No")),
                    machine_type=machine_type(m.get("Machine Type")), ownership=ownership,
                    depot_id=depots.get("Bukit Kemuning"), engine_model=s(m.get("Engine Model")),
                    manufacture_year=int(num(m.get("Manufacture Year"))) if num(m.get("Manufacture Year")) else None,
                    own_date=d(m.get("Machine Own Date")), pma_no=s(m.get("PMA No.")), pma_expiry=d(m.get("PMA Expiry")),
                    pma_certificate_url=s(m.get("PMA Certificate")), pma_renewal_status=s(m.get("PMA Renewal Status")),
                    pma_renewal_submitted=d(m.get("Date Submitted PMA Renewal")), mmhe_epass=s(m.get("EPass MMHE")),
                    mmhe_epass_tracked=d(m.get("EPass MMHE")) is not None, mmhe_epass_expiry=d(m.get("EPass MMHE")),
                    operator_manual_url=s(m.get("Operator Manual")), parts_manual_url=s(m.get("Parts Manual")),
                    service_manual_url=s(m.get("Service Manual")), hidden=b(m.get("Hide")),
                    in_fleet=b(m.get("Average Active")) if "Average Active" in m else True,
                    glide_row_id=s(m.get("🔒 Row ID")),
                )
        rows = list(by_unit.values())
        self.insert("machines", rows, key="unit_id")
        self.machine_by_glide = {r["glide_row_id"]: self.ids["machines"][r["unit_id"]] for r in rows if r["glide_row_id"]}

    def machine_id(self, glide_id=None, unit=None):
        mid = self.machine_by_glide.get(s(glide_id)) if glide_id else None
        if not mid and unit:
            mid = self.ids["machines"].get(s(unit))
        if not mid and (glide_id or unit):
            self.warn["machine not found"] += 1
        return mid

    def rate_card(self, recs):
        rows = [dict(
            model=s(r.get("Model")), machine_type=machine_type(r.get("Machine Type")),
            ownership="cross_rent" if "cross" in (s(r.get("Ownership")) or "").lower() else "own_fleet",
            monthly_rate=num(r.get("Monthly Normal Rate")), monthly_cross_rent=num(r.get("Monthly Cross Rent")),
            weekly_rate=num(r.get("Weekly Normal Rate")), weekly_cross_rent=num(r.get("Weekly Cross Rent")),
            daily_rate=num(r.get("Daily Normal Rate")), daily_cross_rent=num(r.get("Daily Cross Rent")),
        ) for r in recs if s(r.get("Model"))]
        self.insert("rate_card", rows)

    def drivers_vehicles(self, drivers, vehicles):
        rows = []
        for r in drivers:
            if not s(r.get("Name")):
                continue
            rows.append(dict(
                name=s(r.get("Name")), ic_number=s(r.get("Ic Number")), phone=s(r.get("Contact Number")),
                plate_no=s(r.get("Plate Number")), company=s(r.get("Company")), notes=s(r.get("Notes")),
                # Transportation links drivers by "Row ID 2"
                glide_row_id=s(r.get("🔒 Row ID 2")) or s(r.get("🔒 Row ID")), deleted_at=deleted(r),
            ))
        self.insert("drivers", rows, key="glide_row_id")
        rows = []
        for r in vehicles:
            if not s(r.get("Plate Number")):
                continue
            imgs = [s(r.get(k)) for k in ("Image", "Image 2", "Image 3", "Image 4") if s(r.get(k))]
            rows.append(dict(
                plate_no=s(r.get("Plate Number")), vehicle_type=s(r.get("Type")), tonne=num(r.get("Tonne")),
                dimension=s(r.get("Dimension")), image_urls=json.dumps(imgs) if imgs else None, glide_row_id=s(r.get("🔒 Row ID")),
                deleted_at=deleted(r),
            ))
        self.insert("vehicles", rows, key="glide_row_id")

    # ------------------------------------------------ rental
    def rental_jobs(self, rent, transport_rows, comments, mmhe, transfers):
        jobs = []
        skipped = 0
        for r in rent:
            gid = s(r.get("🔒Row ID")) or s(r.get("🔒 Row ID"))
            start, end, rtype = d(r.get("Start Date")), d(r.get("End Date")), rental_type(r.get("Rental Type"))
            if not gid or not start or not end:
                skipped += 1
                continue
            if end < start:
                self.warn["job end before start (swapped)"] += 1
                start, end = end, start
            client = self.ids["clients"].get(s(r.get("Client Row ID"))) or \
                self.client_by_name.get((s(r.get("Client")) or "").upper())
            if not client:
                self.warn["job client not found"] += 1
            status = "cancelled" if b(r.get("Cancel Job")) else ("confirmed" if b(r.get("Firm Job?")) else "tentative")
            jobs.append(dict(
                machine_id=self.machine_id(r.get("Fleet Row ID"), r.get("Equipment ID")), client_id=client,
                sales_pic=s(r.get("Sales PIC")), status=status, start_date=start, end_date=end,
                mob_date=d(r.get("MOB Date")), demob_date=d(r.get("Demob Date")),
                rental_type=rtype or "monthly", rate=num(r.get("Rental Rate")) or 0,
                payment_term_days=int(num(r.get("Payment Term, Days")) or 0) or None,
                transport=transport(r.get("Transport")), transport_charge=num(r.get("Transportation Charges")),
                site_name=s(r.get("Site Location")), site_address=s(r.get("Full Site Address")),
                site_map_url=s(r.get("Location Link")),
                address_line1=s(r.get("Address Line 1")), address_line2=s(r.get("Address Line 2")),
                city=s(r.get("City")), postcode=s(r.get("Postcode")), state=s(r.get("State")),
                site_pic_name=s(r.get("Site PIC Name")), site_pic_phone=s(r.get("Site PIC Phone")),
                remarks=s(r.get("Remarks")), mmhe=b(r.get("MMHE Procedures")),
                mmhe_project=s(r.get("MMHE Project Name")),
                last_alert_date=d(r.get("Recent Alert Invoice")), created_by=s(r.get("Job Created")),
                created_at=ts(r.get("Date Created")) or ts(r.get("Last Update")) or dt.datetime.now(),
                updated_by=s(r.get("Last Update By")) or s(r.get("Updated By")),
                updated_at=ts(r.get("Last Update")) or dt.datetime.now(),
                glide_row_id=gid, deleted_at=deleted(r), deleted_by=s(r.get("Delete By")),
            ))
            if rtype is None:
                self.warn["job rental type missing (set monthly)"] += 1
        self.warn["job rows skipped (no id or dates)"] += skipped
        self.insert("rental_jobs", jobs, key="glide_row_id")
        job = self.ids["rental_jobs"]

        # Movements from the RENT row, with driver and vehicle from Transportation.
        trans = {}
        for t in transport_rows:
            for col, kind in (("Rent Row ID - Mob", "mob"), ("Rent Row ID - Demob", "demob")):
                if s(t.get(col)):
                    trans[(s(t.get(col)), kind)] = t
        moves = []
        for r in rent:
            gid = s(r.get("🔒Row ID")) or s(r.get("🔒 Row ID"))
            if gid not in job:
                continue
            mid = self.machine_id(r.get("Fleet Row ID"), r.get("Equipment ID"))
            for kind, date_col, status_col, by_col, done_col, hm_col in (
                ("mob", "MOB Date", "Mob Status", "Mob By", "Mob Done Date", "Hourmeter Mob"),
                ("demob", "Demob Date", "Demob Status", "Demob By", "Demob Done Date", "Hourmeter Demob"),
            ):
                if not d(r.get(date_col)) and not b(r.get(status_col)):
                    continue
                t = trans.get((gid, kind), {})
                moves.append(dict(
                    job_id=job[gid], machine_id=mid, kind=kind,
                    status="done" if b(r.get(status_col)) else ("cancelled" if b(r.get("Cancel Job")) else "planned"),
                    planned_date=d(r.get(date_col)), done_at=ts(r.get(done_col)), done_by=s(r.get(by_col)),
                    transport=transport(r.get("Transport")),
                    driver_id=self.ids["drivers"].get(s(t.get("Driver Row ID"))),
                    vehicle_id=self.ids["vehicles"].get(s(t.get("Vehicle ID"))),
                    pickup_time=s(t.get("Pick Up Time")),
                    to_location=s(r.get("Site Location")) if kind == "mob" else s(r.get("Demob Site")),
                    hourmeter=num(r.get(hm_col)), glide_row_id=gid, deleted_at=deleted(r),
                ))
        for t in transfers:
            gid = s(t.get("Rent Row ID"))
            moves.append(dict(
                job_id=job.get(gid), machine_id=self.machine_id(None, t.get("Equipment ID")), kind="location_transfer",
                status="done" if b(t.get("Mob Status")) else "planned", planned_date=d(t.get("Mob Date")),
                done_at=ts(t.get("Mob Done Date")), done_by=s(t.get("Mob Done By")), transport=transport(t.get("Transport")),
                driver_id=None, vehicle_id=None, pickup_time=None, to_location=s(t.get("New Location")),
                hourmeter=num(t.get("Hourmeter Mob")), glide_row_id=s(t.get("🔒 Row ID")), deleted_at=deleted(t),
            ))
        self.insert("movements", moves)

        rows = []
        for c in comments:
            gid = s(c.get("Rent Row ID"))
            if gid in job and s(c.get("Comment")):
                rows.append(dict(job_id=job[gid], author=s(c.get("User Name")), body=s(c.get("Comment")),
                                 created_at=ts(c.get("Date")) or dt.datetime.now(), deleted_at=deleted(c)))
            else:
                self.warn["remark without job or text"] += 1
        self.insert("job_remarks", rows)

        rows = []
        for m in mmhe:
            rows.append(dict(
                job_id=job.get(s(m.get("Rent Row ID"))), project_name=s(m.get("Project Name")),
                running_no=s(m.get("Dashboard Running Num")), issue_note=b(m.get("Issue Note")),
                issue_note_no=s(m.get("Issue Note Number")), soc_wdr_submitted=b(m.get("SOC + WDR Sub")),
                soc_wdr_approved=b(m.get("SOC + WDR App")), soc_wdr_no=s(m.get("SOC + WDR Num")),
                so_issued=b(m.get("SO Issuance")), so_no=s(m.get("SO Issuance Num")), cpc_submitted=b(m.get("CPC Sub")),
                glide_row_id=s(m.get("🔒 Row ID")),
            ))
        self.insert("mmhe_paperwork", rows)

    # ------------------------------------------------ accounts
    def invoices(self, salessum, back):
        job = self.ids["rental_jobs"]
        rows = []
        for r in salessum:
            due = d(r.get("Invoice Due Date"))
            if not due and s(r.get("Rent Row ID")):
                # Typed as text (14/01/2025) or left empty on a real invoice: use the invoice date, else the start date.
                m = re.match(r"(\d{1,2})/(\d{1,2})/(\d{4})$", s(r.get("Invoice Due Date")) or "")
                due = dt.date(int(m[3]), int(m[2]), int(m[1])) if m else d(r.get("Actual Invoice Date")) or d(r.get("Start Date"))
                self.warn["invoice line without due date (invoice or start date used)"] += 1
            if not due:
                self.warn["invoice line without due date (skipped)"] += 1
                continue
            cn_amount = num(r.get("CN"))
            rows.append(dict(
                job_id=job.get(s(r.get("Rent Row ID"))), machine_unit_id=s(r.get("Equipment ID")),
                client_name=s(r.get("Client")), period_start=d(r.get("Start Date")), period_end=d(r.get("End Date")),
                due_date=due, rental_type=rental_type(r.get("Rental Type")), rate=num(r.get("Rental Rate")),
                amount_to_invoice=num(r.get("Amount to invoice")), invoiced=b(r.get("Invoiced?")),
                invoice_no=s(r.get("Inv. No.")), invoice_date=d(r.get("Actual Invoice Date")),
                invoiced_amount=num(r.get("Actual Amount Invoiced")), invoiced_by=s(r.get("Invoiced By")),
                payment_term_days=int(num(r.get("Payment Term, Days")) or 0) or None,
                payment_received=b(r.get("Payment Received")), payment_date=d(r.get("Actual Payment Received Date")),
                payment_received_by=s(r.get("Payment Received By")), payment_remarks=s(r.get("Payment Received Remarks")),
                invoice_first_at=ts(r.get("Invoice Date First Update")), invoice_updated_at=ts(r.get("Invoiced Date Update")),
                payment_updated_at=ts(r.get("Payment Received Update Date")),
                cn_issued=b(r.get("CN?")), cn_amount=cn_amount, cn_no=s(r.get("CN Number")), cn_date=d(r.get("CN Actual Date")),
                remarks=s(r.get("Remarks")), glide_row_id=s(r.get("🔒 Row ID")), deleted_at=deleted(r),
                deleted_by=s(r.get("Delete By")), updated_by=s(r.get("Last Update by:")),
            ))
            if rows[-1]["job_id"] is None:
                self.warn["invoice line without job link"] += 1
        self.insert("invoice_lines", rows)
        # Each line Glide marked paid becomes one payment record for the full net amount.
        with self.conn.cursor() as cur:
            cur.execute("""
                insert into payments (line_id, payment_date, amount, remarks, created_by, created_at)
                select id, payment_date, coalesce(invoiced_amount, amount_to_invoice, 0) - coalesce(cn_amount, 0),
                       concat_ws(' ', 'From Glide.', payment_remarks), coalesce(payment_received_by, 'Glide'),
                       coalesce(payment_updated_at, now())
                from invoice_lines where payment_received = 1 and deleted_at is null""")
        rows = [dict(
            job_id=job.get(s(r.get("Rent Row ID"))), client_name=s(r.get("Client")),
            machine_unit_id=s(r.get("Equipment ID")), sales_remarks=s(r.get("Remarks from Sales PIC")),
            issued=b(r.get("Backcharge Issued?")), amount=num(r.get("BackCharge Amount")),
            invoice_no=s(r.get("BackCharge Inv. No.")), invoice_date=d(r.get("Back Charge Inv. Issue date")),
            issued_by=s(r.get("Back Charge Issued By")), created_at=ts(r.get("Date")) or dt.datetime.now(),
            glide_row_id=s(r.get("🔒 Row ID")), deleted_at=deleted(r),
        ) for r in back]
        self.insert("back_charges", rows)

    # ------------------------------------------------ service
    def service_calls(self, rental_calls, service_calls, in_house, tasks):
        job = self.ids["rental_jobs"]
        rows, seen = [], set()
        for src, ih in ((rental_calls, False), (service_calls, False), (in_house, True)):
            for r in src:
                gid = s(r.get("🔒 Row ID"))
                if gid and gid in seen:
                    continue
                seen.add(gid)
                rows.append(dict(
                    job_id=job.get(s(r.get("Rent Row ID"))), machine_id=self.machine_id(None, r.get("Equipment ID")),
                    reported_at=ts(r.get("Date Reported")), reported_by=s(r.get("Reported By")),
                    issue=s(r.get("Issue")) or s(r.get("Reported Issue")), category=s(r.get("Category")),
                    engine_category=s(r.get("Engine Category")), machine_hours=num(r.get("Machine Hour")),
                    assigned_to=s(r.get("Assign Job")), attended_at=ts(r.get("Attend Date")), attended_by=s(r.get("Attend By")),
                    closed=b(r.get("Closed?")), closed_at=ts(r.get("Date Closed")), closed_by=s(r.get("Closed By Service")),
                    service_remarks=s(r.get("Service Remarks")), service_report_no=s(r.get("Service Report Ref.")),
                    chargeable=b(r.get("Chargeable")), amount_to_charge=num(r.get("Amount to Charge")),
                    remarks_to_accounts=s(r.get("Remarks to Accounts")), closed_by_sales=b(r.get("Close by Sales PIC")),
                    photo_before_url=s(r.get("Photo Before")), photo_after_url=s(r.get("Photo After")),
                    in_house=ih, glide_row_id=gid, deleted_at=deleted(r),
                ))
        self.insert("service_calls", rows)
        # The attendance Glide recorded is the call's first visit (created_at stays empty: never put on timesheets).
        with self.conn.cursor() as cur:
            cur.execute("insert into service_visits (call_id, visited_at, attended_by) "
                        "select id, attended_at, attended_by from service_calls where attended_at is not null order by id")
        rows = [dict(
            job_id=job.get(s(t.get("Rent Row ID"))), machine_id=self.machine_by_glide.get(s(t.get("Fleet Row ID"))),
            item=s(t.get("Item")) or "Task", description=s(t.get("Description")) if not isinstance(t.get("Description"), bool) else None,
            done=b(t.get("Status")), added_by=s(t.get("Add By")), added_at=ts(t.get("Add Date")),
            done_by=s(t.get("Complete By")), done_at=ts(t.get("Complete Date")), target_date=d(t.get("Estimation Date")),
            deleted_at=deleted(t),
        ) for t in tasks]
        self.insert("service_tasks", rows)

    def reports(self, wb_s):
        # Newer sheets first so their version wins when a report number repeats.
        sources = [("BL-Inspection Report", "boom_lift"), ("Boom-Report", "boom_lift"),
                   ("SL-Inspection Report", "scissor_lift"), ("Scissor-Report", "scissor_lift")]
        general = ["General Items Available", "Genaral Items Available", "General items Available",
                   "Pre-Operation Inspection Completed", "Function Test Completed", "Maintenance Item Completed",
                   "Machine walkabout with customer", "Operator's Manual", "Safety Manual", "Placards & Decals",
                   "Maintenance Record", "PMA Cert Available", "Additional Items Available"]
        rows, seen = [], set()
        for name, mtype in sources:
            for r in sheet(wb_s, name):
                no = s(r.get("Report No."))
                if not no or no in seen:
                    continue
                when = ts(r.get("Date"))
                if not when:
                    self.warn["report without date (skipped)"] += 1
                    continue
                seen.add(no)
                g = {k: s(r.get(k)) for k in general if s(r.get(k)) and not k.startswith(("Genaral", "General items"))}
                rows.append(dict(
                    report_no=no, machine_id=self.machine_id(None, r.get("Equipment ID")), machine_type=mtype,
                    kind=report_kind(r.get("Job Type")), inspection_type=s(r.get("Inspection Type")), report_date=when,
                    hourmeter=num(r.get("Hour Meter")), customer=s(r.get("Customer")), site_location=s(r.get("Site Location")),
                    boom_type={"IC": "RT"}.get(s(r.get("Boom Type")), s(r.get("Boom Type"))), category=s(r.get("Category")), mob_demob=s(r.get("Mob/Demob")),
                    general_checks=json.dumps(g, ensure_ascii=False) if g else None, remarks=s(r.get("Remarks")),
                    inspected_by_email=s(r.get("Inspected By: (email)")), inspected_by_name=s(r.get("User's Name")),
                    inspected_signature_url=s(r.get("Inspected By : (sign)")), checked_by_name=s(r.get("Checked By: (name)")),
                    checked_signature_url=s(r.get("Checked By: (sign)")), pdf_url=s(r.get("URL")),
                    glide_row_id=s(r.get("🔒 Row ID")),
                ))
        self.insert("inspection_reports", rows, key="report_no")
        rep = self.ids["inspection_reports"]

        # Checklist answers: one sheet per section; "Not Applicable" = item not in this inspection type.
        answers = {}
        for name, key, section in (
            ("Pre-Operational(Visual)", "Report Num", "pre_operational"), ("Function Test", "Report Num", "function_test"),
            ("ServiceMaintenance", "Report Num", "service_maintenance"),
            ("SL-Pre-Operational(Visual)", "Report No.", "pre_operational"), ("SL-Functional Test", "Report No", "function_test"),
            ("SL-ServiceMaintenance", "Report No", "service_maintenance"),
        ):
            ws = wb_s[name]
            raw = list(ws.iter_rows(values_only=True))
            header = [s(h) for h in raw[0]]
            k = header.index(key)
            for r in raw[1:]:
                rid = rep.get(s(r[k]) if k < len(r) else None)
                if not rid:
                    continue
                for i, item in enumerate(header):
                    if i == k or not item or i >= len(r) or "Row ID" in item or item in ("None", "Battery List", "Battery Number"):
                        continue
                    v = s(r[i])
                    if v is None or v == "Not Applicable" or re.match(r"Battery \d+ Voltage", item):
                        continue
                    result = CHECK.get(v)
                    answers[(rid, section, item)] = dict(
                        report_id=rid, section=section, item=item, result=result, value=None if result else v)
        rows = list(answers.values())
        if rows:
            with self.conn.cursor() as cur:
                cur.executemany(
                    "insert into checklist_answers (report_id, section, item, result, value) values (%s,%s,%s,%s,%s)",
                    [(a["report_id"], a["section"], a["item"], a["result"], a["value"]) for a in rows])
            self.counts["checklist_answers"] += len(rows)

        # Battery readings
        rows = []
        for name in ("Battery-Boom Lift", "Battery-Scissor Lift"):
            for r in sheet(wb_s, name):
                rid = rep.get(s(r.get("Report Num")))
                if rid and num(r.get("Battery Voltage")) is not None and not deleted(r):
                    rows.append(dict(report_id=rid, label=s(r.get("Label")) or s(r.get("Count")), voltage=num(r.get("Battery Voltage"))))
        self.insert("battery_readings", rows)

        # Parts replaced
        rows = []
        for name in ("BL-Part Replaced", "SL-Part Replaced"):
            for r in sheet(wb_s, name):
                rid = rep.get(s(r.get("Report No")))
                if rid and s(r.get("Part Name")):
                    rows.append(dict(report_id=rid, part_name=s(r.get("Part Name"))))
        self.insert("parts_replaced", rows)

        # Photos: Cloudinary compressed copies only (zul, 16 Dec 2026). Drive ids are filled by the copy script.
        rows = []
        for name in ("Photo", "SL-Photo"):
            for r in sheet(wb_s, name):
                rid = rep.get(s(r.get("Report No")))
                if not rid:
                    continue
                for col, url in r.items():
                    m = re.match(r"^([A-G]\d) Clo?u?dinary", col or "")
                    if m and s(url) and "cloudinary" in s(url):
                        rows.append(dict(report_id=rid, slot=m.group(1), source_url=s(url)))
        for name in ("BL-Photo Add", "SL-Additional Photo"):
            for r in sheet(wb_s, name):
                rid = rep.get(s(r.get("Report No")))
                url = s(r.get("Image Cloudinary")) or s(r.get("Cloudinary Image"))
                if rid and url and "cloudinary" in url:
                    rows.append(dict(report_id=rid, slot="additional", title=s(r.get("Title")),
                                     description=s(r.get("Description")), source_url=url))
        self.insert("photos", rows)

    # ------------------------------------------------ derived
    def finish(self):
        with self.conn.cursor() as cur:
            # Latest hourmeter per machine from reports and movements.
            cur.execute("""
                update machines m join (
                  select machine_id, h from (
                    select machine_id, h, row_number() over (partition by machine_id order by at desc) rn from (
                      select machine_id, hourmeter h, report_date at from inspection_reports where hourmeter > 0
                      union all
                      select machine_id, hourmeter, coalesce(done_at, planned_date) from movements where hourmeter > 0
                    ) z where machine_id is not null) ranked where rn = 1) x on x.machine_id = m.id
                set m.current_hourmeter = x.h""")

    def write_report(self, path):
        lines = ["# Glide import check report", "", f"Run: {dt.datetime.now():%Y-%m-%d %H:%M}", "",
                 "| Table | Rows imported |", "| --- | ---: |"]
        lines += [f"| {t} | {n:,} |" for t, n in sorted(self.counts.items())]
        lines += ["", "| Warning | Count |", "| --- | ---: |"]
        lines += [f"| {w} | {n:,} |" for w, n in self.warn.most_common()] or ["| none | 0 |"]
        with self.conn.cursor() as cur:
            cur.execute("""select date_format(due_date, '%Y-%m-01') m, count(*), sum(invoiced_amount)
                           from invoice_lines where deleted_at is null and due_date >= current_date - interval 6 month
                           group by 1 order by 1""")
            lines += ["", "Invoice totals, last 6 months (compare with Glide):", "",
                      "| Month | Lines | Invoiced RM |", "| --- | ---: | ---: |"]
            lines += [f"| {dt.date.fromisoformat(m):%b %Y} | {n} | {(t or 0):,.2f} |" for m, n, t in cur.fetchall()]
        with open(path, "w") as f:
            f.write("\n".join(lines) + "\n")


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--rental", required=True)
    ap.add_argument("--service", required=True)
    ap.add_argument("--db", required=True)
    ap.add_argument("--report", default="import_report.md")
    a = ap.parse_args()

    wr = openpyxl.load_workbook(a.rental, read_only=True, data_only=True)
    ws = openpyxl.load_workbook(a.service, read_only=True, data_only=True)
    u = urlparse(a.db)  # mysql://user:password@host:3306/database
    conn = pymysql.connect(host=u.hostname or "localhost", port=u.port or 3306, user=unquote(u.username or "root"),
                           password=unquote(u.password or ""), database=u.path.lstrip("/"), charset="utf8mb4",
                           autocommit=False)
    with conn:
        with conn.cursor() as cur:
            cur.execute("set @skip_overdue_check = 1")  # history predates the overdue-service rule
        imp = Importer(conn)
        imp.staff(sheet(wr, "Users"), sheet(ws, "Users"))
        imp.clients(sheet(wr, "Client List"))
        imp.machines(sheet(wr, "FLEET"), sheet(wr, "Cross Rent"), sheet(ws, "Fleet"))
        imp.rate_card(sheet(wr, "Rental Rate"))
        imp.drivers_vehicles(sheet(wr, "Driver Details"), sheet(wr, "Vehicle"))
        imp.rental_jobs(sheet(wr, "RENT"), sheet(wr, "Transportation"), sheet(wr, "Comment"),
                        sheet(wr, "MMHE"), sheet(wr, "Location Transfer"))
        imp.invoices(sheet(wr, "SALESSUM"), sheet(wr, "Back Charge"))
        imp.service_calls(sheet(wr, "ServiceCalls"), sheet(ws, "ServiceCall"), sheet(ws, "ServiceCall(InHouse)"),
                          sheet(wr, "Status Service"))
        imp.reports(ws)
        imp.finish()
        with conn.cursor() as cur:
            cur.execute("set @skip_overdue_check = 0")
        imp.write_report(a.report)
        conn.commit()
    print(open(a.report).read())


if __name__ == "__main__":
    main()
