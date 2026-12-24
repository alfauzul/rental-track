"""The Glide HR App spreadsheet ("HR App.xlsx") as staging tables for build_refresh.py.

People are matched to staff accounts on the live server by email (else by Glide row id), so rows carry a person
number (pid) that the switch-over turns into the staff id. Attachments and selfies sit on Glide's storage: they
are downloaded, shrunk and zipped for storage/app/hr on the server, where the app checks who may open them.
"""

import datetime as dt
import hashlib
import io
import os
import urllib.request
import zipfile
from collections import Counter, defaultdict
from concurrent.futures import ThreadPoolExecutor

import openpyxl

from import_glide import d, num, s, sheet, ts

SHEETS = ["Users", "Leave", "Timeoff", "TimesheetDAY", "TimesheetACT", "Attendance", "Gazzetted Holiday", "Leave Summary", "Leave Summary 2025", "Leave Summary 2024"]
LEAVE_TYPES = {"annual": "annual", "medical": "medical", "non-pay": "nonpay", "emergency": "emergency", "compassionate": "compassionate",
               "hospitalization": "hospitalization", "exam": "exam", "maternity": "maternity"}
STATUS = {"Approved": "approved", "Cancelled": "cancelled", "Rejected": "rejected", "Pending Approval": "pending", "New": "draft"}
SITES = {"Site (local) , specify": "Site (local)", "Site (o/station) , specify": "Site (o/station)"}
YEARS = {2026: "Leave Summary", 2025: "Leave Summary 2025", 2024: "Leave Summary 2024"}
STORAGE = "https://storage.googleapis.com/glide-prod.appspot.com/"

DDL = {
    "new_hr_people": "pid INT PRIMARY KEY, name VARCHAR(255) NOT NULL, email VARCHAR(255) NOT NULL, glide_row_id VARCHAR(64), supervisor VARCHAR(255), staff_id BIGINT UNSIGNED",
    "new_hr_attendance": "id INT PRIMARY KEY, pid INT NOT NULL, in_at DATETIME NOT NULL, in_photo VARCHAR(160) NOT NULL, out_at DATETIME, out_photo VARCHAR(160)",
    "new_hr_leaves": "id INT PRIMARY KEY, pid INT NOT NULL, type VARCHAR(20) NOT NULL, start_date DATE NOT NULL, end_date DATE NOT NULL, days DECIMAL(4,1) NOT NULL, "
                     "remarks VARCHAR(255) NOT NULL, address VARCHAR(255) NOT NULL, attachment VARCHAR(160), status VARCHAR(20) NOT NULL, approver_pid INT, decision_note VARCHAR(255), decided_at DATETIME",
    "new_hr_timeoffs": "id INT PRIMARY KEY, pid INT NOT NULL, off_date DATE NOT NULL, start_time TIME NOT NULL, end_time TIME NOT NULL, hours DECIMAL(4,2) NOT NULL, "
                       "remarks VARCHAR(255) NOT NULL, status VARCHAR(20) NOT NULL, approver_pid INT, decision_note VARCHAR(255), decided_at DATETIME",
    "new_hr_timesheets": "id INT PRIMARY KEY, pid INT NOT NULL, work_date DATE NOT NULL, hours DECIMAL(4,2) NOT NULL, status VARCHAR(20) NOT NULL, approver_pid INT, decided_at DATETIME, "
                         "late_on DATE, UNIQUE KEY one_per_day (pid, work_date)",
    "new_hr_timesheet_items": "id INT PRIMARY KEY, ts_id INT NOT NULL, activity VARCHAR(80) NOT NULL, loc VARCHAR(10), issue_no VARCHAR(60) NOT NULL, site VARCHAR(80) NOT NULL, "
                              "site_detail VARCHAR(120) NOT NULL, owner_name VARCHAR(80) NOT NULL, machine_id VARCHAR(80) NOT NULL, hours DECIMAL(4,2) NOT NULL, description VARCHAR(500) NOT NULL",
    "new_hr_leave_years": "pid INT NOT NULL, year SMALLINT NOT NULL, entitled DECIMAL(5,1), accumulated DECIMAL(5,1), prev DECIMAL(5,1), note VARCHAR(200) NOT NULL, PRIMARY KEY (pid, year)",
    "new_hr_holidays": "hdate DATE PRIMARY KEY, name VARCHAR(120) NOT NULL",
}


def cut(v, n):
    return (s(v) or "")[:n]


class HrImport:
    def __init__(self, path):
        wb = openpyxl.load_workbook(path, read_only=True, data_only=True)
        self.data = {n: sheet(wb, n) if not n.startswith("Leave Summary") else list(wb[n].iter_rows(values_only=True)) for n in SHEETS}
        self.warn = Counter()
        self.notes = []
        self.files = {}  # url -> path below storage/app/hr
        self.rows = {t: [] for t in DDL}
        self.people()
        self.leaves()
        self.timeoffs()
        self.timesheets()
        self.attendance()
        self.years()
        self.holidays()

    # ---- people
    def people(self):
        self.users, self.by_email, self.pids = {}, {}, {}
        for u in self.data["Users"]:
            name, email = s(u.get("Name")), (s(u.get("Email")) or "").lower()
            if name and email:
                self.users.setdefault(name, u)  # a second account with the same name comes later in the sheet
                self.by_email[email] = name

    def pid(self, who):
        """Person number for a name or an email in the sheet; None when HR does not know them."""
        who = s(who)
        name = self.by_email.get((who or "").lower(), who)
        if not name or name not in self.users:
            return None
        if name not in self.pids:
            u = self.users[name]
            self.pids[name] = len(self.pids) + 1
            self.rows["new_hr_people"].append((self.pids[name], name, s(u["Email"]).lower(), s(u.get("🔒 Row ID")), s(u.get("Supervisor")), None))
        return self.pids[name]

    def add(self, table, *values):
        self.rows[table].append((len(self.rows[table]) + 1, *values))
        return len(self.rows[table])

    def file(self, url, folder):
        url = s(url)
        if not url or not url.startswith(STORAGE):
            return None
        ext = "pdf" if url.split("?")[0].lower().endswith(".pdf") else "jpg"
        self.files.setdefault(url, f"{folder}/{hashlib.sha256(url.encode()).hexdigest()[:32]}.{ext}")
        return "local:" + self.files[url]

    # ---- records
    def leaves(self):
        for r in self.data["Leave"]:
            kind = (s(r.get("Leave Type")) or "").lower().removesuffix(" leave")
            if kind == "gazzetted holiday" or not s(r.get("Name")):
                continue
            pid, a, z, status = self.pid(r["Name"]), d(r.get("Date Start")), d(r.get("Date End")), STATUS.get(s(r.get("Approval Status")))
            if not (pid and a and z and status and kind in LEAVE_TYPES):
                self.warn["leave skipped (no person, date, type or status)"] += 1
                continue
            half = s(r.get("AM or PM"))
            text = " ".join(x for x in (s(r.get("Remarks")), f"({half})" if half else None) if x)
            note = s(r.get("Cancellation Remark")) if status == "cancelled" else s(r.get("Supervisor Remarks"))
            self.add("new_hr_leaves", pid, LEAVE_TYPES[kind], min(a, z), max(a, z), num(r.get("No of Days")) or 0, text[:255], cut(r.get("Address During Leave"), 255),
                     self.file(r.get("Emergency Leave Attachment"), "files"), status, self.pid(r.get("Approved By")), note and note[:255], ts(r.get("Approved Date")))

    def timeoffs(self):
        for r in self.data["Timeoff"]:
            pid, a, z, status = self.pid(r.get("Name")), ts(r.get("From")), ts(r.get("To")), STATUS.get(s(r.get("Status")))
            if not (pid and a and z and status):
                self.warn["time off skipped (no date or status)"] += 1
                continue
            hours = round((z - a).total_seconds() / 3600, 2)
            if hours <= 0:
                self.warn["time off with no hours in Glide (kept as 0 hours)"] += 1
                hours = 0
            self.add("new_hr_timeoffs", pid, a.date(), a.time(), z.time(), hours, cut(r.get("Remarks"), 255), status, self.pid(r.get("Approved By")),
                     (cut(r.get("Cancellation Remarks"), 255) or None) if status == "cancelled" else None, ts(r.get("Approved Date")))

    def timesheets(self):
        items = defaultdict(list)
        for r in self.data["TimesheetACT"]:
            pid, day, h = self.pid(r.get("Name")), d(r.get("Date")), num(r.get("Hour"))
            if pid and day:
                r["Hour"] = h or 0
                items[pid, day].append(r)
            else:
                self.warn["timesheet activity skipped (blank row)"] += 1
        days = {}
        rank = {"approved": 3, "pending": 2, "rejected": 1, "draft": 0}
        for r in self.data["TimesheetDAY"]:
            pid, day, status = self.pid(r.get("Name")), d(r.get("DATE")), STATUS.get(s(r.get("Status")))
            if not (pid and day and status) or (pid, day) not in items:
                self.warn["timesheet day skipped (blank, or no activity on it)"] += 1
                continue
            if (pid, day) in days:
                self.warn["second timesheet for the same person and day (merged)"] += 1
                if rank[status] <= rank[days[pid, day][0]]:
                    continue
            days[pid, day] = (status, r)
        for key in items.keys() - days.keys():
            self.warn["activities without a timesheet day (kept as draft)"] += 1
            days[key] = ("draft", {})
        for (pid, day), (status, r) in sorted(days.items(), key=lambda x: (x[0][1], x[0][0])):
            late = d(r.get("Submission Date")) if s(r.get("Late Submission")) else None
            decided = status in ("approved", "rejected")
            ts_id = self.add("new_hr_timesheets", pid, day, round(sum(num(i["Hour"]) for i in items[pid, day]), 2), status,
                             self.pid(r.get("Approved By")) if decided else None, ts(r.get("Approved Date")) if decided else None, late)
            for i in items[pid, day]:
                site = s(i.get("Site")) or "-"
                self.add("new_hr_timesheet_items", ts_id, cut(i.get("Activity"), 80) or "Misc", {"In-House": "in_house", "On Site": "on_site"}.get(s(i.get("In House or On Site"))),
                         cut(i.get("Issue Number for Inspection/repair/trouble shoot"), 60), SITES.get(site, site)[:80], cut(i.get("Other Site"), 120), cut(i.get("Owner"), 80) or "NA",
                         cut(i.get("Machine ID"), 80) or "-", num(i["Hour"]), cut(i.get("Remarks"), 500))

    def attendance(self):
        for r in self.data["Attendance"]:
            pid, a = self.pid(r.get("Name")), ts(r.get("Clock In"))
            photo = self.file(r.get("Clock-in Selfie"), "attendance")
            if not (pid and a and photo):
                self.warn["attendance skipped (no person, time or selfie)"] += 1
                continue
            self.add("new_hr_attendance", pid, a, photo, ts(r.get("Clock Out")), self.file(r.get("Clock Out Selfie"), "attendance"))

    # ---- leave figures and holidays
    def years(self):
        self.balance = {}
        for year, name in YEARS.items():
            rows = self.data[name]
            head = [s(h) for h in rows[1]]
            col = {k: head.index(k) for k in ("Acc. Leave <=2021 In Current Year", "B/F Leave Previous Year", "Leave Entitled This year", "Balance Leave", "Total Leave Taken in the current year.")}
            for r in rows[2:]:
                who = s(r[0])
                if not who or (who not in self.pids and not any(num(r[i]) for i in col.values())):
                    continue  # an unused line for someone without HR records
                pid = self.pid(who)
                if not pid:
                    self.warn["leave figures without a person"] += 1
                    continue
                e, a, p = (num(r[col[k]]) or 0 for k in ("Leave Entitled This year", "Acc. Leave <=2021 In Current Year", "B/F Leave Previous Year"))
                self.rows["new_hr_leave_years"].append((pid, year, e, a, p, "From the HR App"))
                self.balance[pid, year] = (num(r[col["Total Leave Taken in the current year."]]) or 0, num(r[col["Balance Leave"]]) or 0)

    def holidays(self):
        seen = {}
        for r in self.data["Gazzetted Holiday"]:
            day = d(r.get("Date"))
            if not day and s(r.get("Date")):
                try:
                    day = dt.datetime.strptime(s(r["Date"]), "%d/%m/%Y").date()
                except ValueError:
                    self.warn["holiday date not readable"] += 1
            if day and s(r.get("Desc.")):
                seen.setdefault(day, cut(r["Desc."], 120))
        self.rows["new_hr_holidays"] = sorted(seen.items())

    # ---- output
    def store(self, cur):
        for t, cols in DDL.items():
            cur.execute(f"DROP TABLE IF EXISTS {t}")
            cur.execute(f"CREATE TABLE {t} ({cols}) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci")
            if self.rows[t]:
                cur.executemany(f"INSERT INTO {t} VALUES ({', '.join(['%s'] * len(self.rows[t][0]))})", self.rows[t])

    def zip_files(self, path, cache):
        """Photos are shrunk to 1600 px (selfies 1000 px); PDFs go as they are. Returns the files that failed."""
        from PIL import Image, ImageOps
        try:
            from pillow_heif import register_heif_opener
            register_heif_opener()
        except ImportError:
            pass
        os.makedirs(cache, exist_ok=True)

        def one(item):
            url, name = item
            kept = os.path.join(cache, hashlib.md5(url.encode()).hexdigest())
            try:
                if not os.path.exists(kept):
                    data = urllib.request.urlopen(url, timeout=60).read()
                    with open(kept, "wb") as f:
                        f.write(data)
                raw = open(kept, "rb").read()
                if raw[:5] == b"%PDF-":
                    return name, raw, None if name.endswith(".pdf") else "a PDF named as a photo"
                im = ImageOps.exif_transpose(Image.open(io.BytesIO(raw)))
                size = 1000 if name.startswith("attendance/") else 1600
                im.thumbnail((size, size))
                out = io.BytesIO()
                im.convert("RGB").save(out, "JPEG", quality=82)
                return name, out.getvalue(), None if name.endswith(".jpg") else "a photo named as a PDF"
            except Exception as e:
                return name, None, str(e)

        failed = []
        with ThreadPoolExecutor(4) as pool, zipfile.ZipFile(path, "w", zipfile.ZIP_STORED) as z:
            for name, data, error in pool.map(one, sorted(self.files.items(), key=lambda x: x[1])):
                if error:
                    failed.append(f"{name}: {error}")
                if data:
                    z.writestr(f"rentaltrack/storage/app/hr/{name}", data)
        return failed
