"""Build the SQL files that replace all records on the live server with a fresh Glide export.

    python -I build_refresh.py --rental "Rental Tracking v3.xlsx" --service "Service Apps.xlsx" \
        --hr "HR App.xlsx" --export-date 2026-12-28 --db "mysql://user:password@localhost:3306/rt_refresh" --out DIR

--db is a local scratch database (its name must contain "refresh"); it is dropped and made again.
Nothing here connects to the live server. Output:

    1-load-new-data.sql.gz   puts the new data in new_ tables beside the live ones; the app does not see it
    2-hr-files.zip           HR attachments and selfies, for storage/app/hr on the server
    3-switch-over.sql        in one transaction: clears the old records, moves the new ones in, shows a count check
    refresh-report.md        row counts, warnings, and anything to look at before the switch-over

Kept as they are on the server (never touched): staff, access levels, app settings (email, side menu, Google
Drive, push keys), HR profiles and HR settings. Holidays are added to; leave figures come from the HR App. Machine categories set in the app are kept too.
The output holds business and personal data: never commit it.
"""

import argparse
import datetime as dt
import gzip
import json
import os
import re
import subprocess
import sys
from urllib.parse import unquote, urlparse

import openpyxl
import pymysql

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)
import import_glide  # noqa: E402
import import_hr  # noqa: E402

ROOT = os.path.dirname(os.path.dirname(HERE))
HEADERS = os.path.join(HERE, "glide_headers.json")

# Replaced with the Glide export. Parents before children: filled in this order, cleared in reverse.
REPLACED = [
    "clients", "machines", "rate_card", "drivers", "vehicles", "rental_jobs", "job_remarks", "movements",
    "mmhe_paperwork", "invoice_lines", "payments", "back_charges", "service_calls", "service_tasks",
    "service_visits", "inspection_reports", "checklist_answers", "battery_readings", "parts_replaced", "photos",
]
# Trial records: cleared. The hr_ ones among them are filled from the HR App. Children before parents.
CLEARED = [
    "service_task_updates", "user_notifications", "audit_log",
    "hr_auto_entries", "hr_timesheet_items", "hr_timesheets", "hr_leaves", "hr_timeoffs", "hr_attendance",
    "hr_month_locks", "hr_audit_log",
]
# HR App: staging table -> how its rows go in. {p} = staff id of the person, {a} = of whoever decided.
HR_JOIN = " JOIN new_hr_people u ON u.pid = x.pid"
HR_APPROVER = " LEFT JOIN new_hr_people a ON a.pid = x.approver_pid"
HR_FILL = [
    ("hr_attendance", "INSERT INTO hr_attendance (id, user_id, in_at, in_photo, out_at, out_photo) SELECT x.id, u.staff_id, x.in_at, x.in_photo, x.out_at, x.out_photo FROM new_hr_attendance x" + HR_JOIN),
    ("hr_leaves", "INSERT INTO hr_leaves (id, user_id, type, start_date, end_date, days, remarks, address, attachment, status, approver_id, decision_note, decided_at) "
                  "SELECT x.id, u.staff_id, x.type, x.start_date, x.end_date, x.days, x.remarks, x.address, x.attachment, x.status, a.staff_id, x.decision_note, x.decided_at FROM new_hr_leaves x" + HR_JOIN + HR_APPROVER),
    ("hr_timeoffs", "INSERT INTO hr_timeoffs (id, user_id, off_date, start_time, end_time, hours, remarks, status, approver_id, decision_note, decided_at) "
                    "SELECT x.id, u.staff_id, x.off_date, x.start_time, x.end_time, x.hours, x.remarks, x.status, a.staff_id, x.decision_note, x.decided_at FROM new_hr_timeoffs x" + HR_JOIN + HR_APPROVER),
    ("hr_timesheets", "INSERT INTO hr_timesheets (id, user_id, work_date, hours, status, approver_id, decided_at, late_on) "
                      "SELECT x.id, u.staff_id, x.work_date, x.hours, x.status, a.staff_id, x.decided_at, x.late_on FROM new_hr_timesheets x" + HR_JOIN + HR_APPROVER),
    ("hr_timesheet_items", "INSERT INTO hr_timesheet_items (id, ts_id, activity, loc, issue_no, site, site_detail, owner_name, machine_id, hours, description) "
                           "SELECT id, ts_id, activity, loc, issue_no, site, site_detail, owner_name, machine_id, hours, description FROM new_hr_timesheet_items"),
]
MATCH_PEOPLE = """UPDATE new_hr_people p SET p.staff_id = COALESCE(
  (SELECT MIN(s.id) FROM staff s WHERE s.email = p.email), (SELECT MIN(s.id) FROM staff s WHERE s.glide_row_id = p.glide_row_id));
"""
KEPT = [
    "staff", "staff_access", "role_defaults", "password_reset_tokens", "push_subscriptions", "app_settings", "depots",
    "hr_profiles", "hr_leave_years", "hr_worktypes", "hr_worktime_days", "hr_holidays", "hr_ts_options",
]


def statements(path, start):
    """The statements of an update file that begin with `start`."""
    text = re.sub(r"^\s*--.*$", "", open(path, encoding="utf-8").read(), flags=re.M)
    return [q.strip() for q in text.split(";\n") if q.strip().startswith(start)]


def check_headers(books):
    """Column names the export no longer has: the importer would silently read them as empty."""
    now = {b: {ws.title: [str(c).strip() for c in next(ws.iter_rows(values_only=True), ()) if c is not None]
               for ws in wb.worksheets} for b, wb in books.items()}
    old = json.load(open(HEADERS, encoding="utf-8"))
    problems = []
    for book, sheets in old.items():
        for name, cols in sheets.items():
            if name not in now[book]:
                problems.append(f"{book}: sheet '{name}' is missing")
            else:
                problems += [f"{book} / {name}: column '{c}' is missing" for c in cols if c not in now[book][name]]
    return problems


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--rental", required=True)
    ap.add_argument("--service", required=True)
    ap.add_argument("--hr", required=True, help="the HR App export")
    ap.add_argument("--files-cache", default="hr-files-cache", help="folder that keeps downloaded HR files between runs")
    ap.add_argument("--export-date", required=True, type=dt.date.fromisoformat, help="the day zul exported the data")
    ap.add_argument("--db", required=True)
    ap.add_argument("--out", required=True)
    ap.add_argument("--accept-missing-columns", action="store_true")
    a = ap.parse_args()

    u = urlparse(a.db)
    name = u.path.lstrip("/")
    if "refresh" not in name:
        sys.exit("--db must be a scratch database with 'refresh' in its name: it is dropped and made again.")

    problems = check_headers({"rental": openpyxl.load_workbook(a.rental, read_only=True, data_only=True),
                              "service": openpyxl.load_workbook(a.service, read_only=True, data_only=True)})
    if problems and not a.accept_missing_columns:
        sys.exit("The export differs from the one the importer was written for:\n  " + "\n  ".join(problems))

    host, port, user, pw = u.hostname or "localhost", u.port or 3306, unquote(u.username or "root"), unquote(u.password or "")
    env = {**os.environ, "MYSQL_PWD": pw}
    login = ["-h", host, "-P", str(port), "-u", user]
    os.makedirs(a.out, exist_ok=True)
    report_path = os.path.join(a.out, "refresh-report.md")

    subprocess.run(["mysql", *login, "-e", f"DROP DATABASE IF EXISTS `{name}`; CREATE DATABASE `{name}` "
                    "CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"], env=env, check=True)
    with open(os.path.join(ROOT, "database/schema.sql"), encoding="utf-8") as f:
        subprocess.run(["mysql", *login, name], stdin=f, env=env, check=True)
    started = dt.datetime.now().replace(microsecond=0)
    sys.argv = ["import_glide.py", "--rental", a.rental, "--service", a.service, "--db", a.db, "--report", report_path]
    import_glide.main()

    conn = pymysql.connect(host=host, port=port, user=user, password=pw, database=name, charset="utf8mb4", autocommit=True)
    cur = conn.cursor()

    def rows(sql):
        cur.execute(sql)
        return cur.fetchall()

    # Every table must have been decided on, so one added by a later update is not forgotten.
    tables = {r[0] for r in rows("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'")}
    undecided = tables ^ set(REPLACED + CLEARED + KEPT)
    if undecided:
        sys.exit(f"Decide in build_refresh.py whether to replace, clear or keep: {', '.join(sorted(undecided))}")

    # The corrections that updates made to the Glide data.
    cur.execute("UPDATE inspection_reports SET completed_at = report_date WHERE completed_at IS NULL")
    cur.execute("UPDATE machines SET machine_type = 'awp' WHERE model IN ('AWP-30S AC', 'AWP-40S', '30AM', '41AM', 'JLG-AM30')")
    cur.execute("UPDATE machines SET hidden = 1 WHERE ownership = 'own_fleet' AND in_fleet = 0")
    upd = os.path.join(ROOT, "database/updates")
    for f in ("update-51-cross-rent-fix.sql", "update-67-machine-category.sql"):
        found = statements(os.path.join(upd, f), "UPDATE machines")
        assert len(found) == 1, f
        cur.execute(found[0])
    # Old jobs without a logged date in Glide got the time of this run: use their start date, so they do not
    # come up as the newest jobs in the Rental list.
    cur.execute("UPDATE rental_jobs SET created_at = LEAST(start_date, %s), updated_at = updated_at WHERE created_at >= %s", (a.export_date, started))
    # Glide has billed up to the day of the export, so the app's own billing starts the day after.
    cur.execute("UPDATE rental_jobs SET last_alert_date = GREATEST(COALESCE(last_alert_date, %s), %s)", (a.export_date, a.export_date))
    # Days added to a rental after the export (extensions) are for the app to bill, whenever they start.
    cur.execute("UPDATE rental_jobs SET glide_end_date = end_date WHERE glide_row_id IS NOT NULL")

    hr = import_hr.HrImport(a.hr)
    hr.store(cur)
    failed_files = hr.zip_files(os.path.join(a.out, "2-hr-files.zip"), a.files_cache)

    counts = {t: rows(f"SELECT COUNT(*) FROM `{t}`")[0][0] for t in REPLACED}
    counts |= {t: len(hr.rows[f"new_{t}"]) for t, _ in HR_FILL}

    # ---- file 1
    head = f"-- Rental Track: Glide data exported {a.export_date:%d %b %Y}, loaded into new_ tables beside the live ones.\n" \
           "-- Safe to import at any time, and again: the app does not use these tables until 3-switch-over.sql.\n"
    with gzip.open(os.path.join(a.out, "1-load-new-data.sql.gz"), "wt", encoding="utf-8") as out:
        out.write(head + "SET NAMES utf8mb4;\nSET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO';\n\n")
        out.write("DROP TABLE IF EXISTS new_ready;\n")
        for t in REPLACED:
            out.write(f"DROP TABLE IF EXISTS new_{t};\nCREATE TABLE new_{t} LIKE {t};\n")
        out.write("CREATE TABLE new_ready (tbl VARCHAR(64) PRIMARY KEY, expected INT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\n\n")
        for t in REPLACED:
            dump = subprocess.run(["mysqldump", *login, "--no-create-info", "--complete-insert", "--compact", "--skip-triggers",
                                   "--single-transaction", "--net-buffer-length=400000", "--default-character-set=utf8mb4", name, t],
                                  env=env, check=True, capture_output=True).stdout.decode("utf-8")
            for line in dump.split("\n"):
                if line.startswith(f"INSERT INTO `{t}` "):
                    line = f"INSERT INTO `new_{t}` " + line[len(f"INSERT INTO `{t}` "):]
                if line.startswith("/*M!"):  # MariaDB client-only line
                    continue
                out.write(line + "\n")
        out.write(subprocess.run(["mysqldump", *login, "--add-drop-table", "--complete-insert", "--skip-comments", "--skip-add-locks", "--skip-lock-tables", "--skip-disable-keys", "--single-transaction",
                                  "--net-buffer-length=400000", "--default-character-set=utf8mb4", name, *import_hr.DDL], env=env, check=True, capture_output=True)
                  .stdout.decode("utf-8").replace("/*M!999999\\- enable the sandbox mode */", ""))
        # Written last: a load that stopped halfway has no new_ready rows, and the switch-over refuses to run.
        out.write("INSERT INTO new_ready VALUES " + ",".join(f"('{t}',{n})" for t, n in counts.items()) + ";\n")
        out.write("\n" + check_sql("new_", counts) + "\n")
        out.write("\n-- People in the HR App without an account here: must be empty before the switch-over.\n" + MATCH_PEOPLE)
        out.write("SELECT name AS hr_person_without_account, email FROM new_hr_people WHERE staff_id IS NULL;\n")
        out.write("\n-- Supervisors that differ between the HR App and here. Those set here are kept.\n"
                  "SELECT p.name AS person, p.supervisor AS supervisor_in_hr_app, h.name AS supervisor_kept FROM new_hr_people p JOIN hr_profiles f ON f.staff_id = p.staff_id "
                  "LEFT JOIN staff h ON h.id = f.supervisor_id WHERE COALESCE(p.supervisor, '') <> COALESCE(h.name, '') AND p.supervisor <> p.name;\n")
        glide_staff = rows("SELECT name, email, role FROM staff WHERE active = 1 ORDER BY name")
        out.write("\n-- People in Glide without an account here. Nobody is added automatically.\n")
        out.write("SELECT g.* FROM (" + " UNION ALL ".join(
            f"SELECT {conn.escape(n)} COLLATE utf8mb4_unicode_ci AS in_glide_but_no_account, {conn.escape(e)} COLLATE utf8mb4_unicode_ci AS email" for n, e, _ in glide_staff)
            + ") g LEFT JOIN staff s ON s.email = g.email WHERE s.id IS NULL;\n")

    # ---- file 2
    cols = {t: ", ".join(f"`{r[0]}`" for r in rows(
        "SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() "
        f"AND table_name = '{t}' ORDER BY ordinal_position")) for t in REPLACED}
    with open(os.path.join(a.out, "3-switch-over.sql"), "w", encoding="utf-8") as out:
        out.write(f"""-- Rental Track: clears the old records and puts in the Glide data of {a.export_date:%d %b %Y}.
-- THIS CANNOT BE UNDONE without a backup: export the whole database in phpMyAdmin first.
-- Needs 1-load-new-data.sql.gz. All or nothing: if anything fails, the old records stay.
SET NAMES utf8mb4;

-- Stops here with an error ("returns more than 1 row") if the new data is not completely loaded,
-- or if someone in the HR App has no account here.
{MATCH_PEOPLE}SELECT IF((SELECT COUNT(*) FROM new_ready) = {len(counts)}
  AND (SELECT COUNT(DISTINCT staff_id) FROM new_hr_people) = (SELECT COUNT(*) FROM new_hr_people)
""")
        for t in counts:
            out.write(f"  AND (SELECT COUNT(*) FROM new_{t}) = (SELECT expected FROM new_ready WHERE tbl = '{t}')\n")
        out.write("""  , 'New data complete', (SELECT tbl FROM (SELECT 'not' AS tbl UNION ALL SELECT 'complete') z)) AS check_before_start;

-- Machine categories set in the app stay with their machine.
UPDATE new_machines n JOIN machines m ON m.unit_id = n.unit_id SET n.category = m.category WHERE m.category IS NOT NULL;

START TRANSACTION;

""")
        for t in CLEARED + REPLACED[::-1]:
            out.write(f"DELETE FROM {t};\n")
        out.write("\n")
        for t in REPLACED:
            out.write(f"INSERT INTO {t} ({cols[t]}) SELECT {cols[t]} FROM new_{t};\n")
        out.write("\n-- HR App\n" + "".join(f"{q};\n" for _, q in HR_FILL))
        out.write("""INSERT INTO hr_leave_years (user_id, year, entitled, accumulated, prev, note, updated_at)
  SELECT u.staff_id, x.year, x.entitled, x.accumulated, x.prev, x.note, NOW() FROM new_hr_leave_years x JOIN new_hr_people u ON u.pid = x.pid
  ON DUPLICATE KEY UPDATE entitled = VALUES(entitled), accumulated = VALUES(accumulated), prev = VALUES(prev), note = VALUES(note), updated_at = VALUES(updated_at);
DELETE FROM hr_holidays WHERE hdate = '2026-12-24' AND name = 'Christmas';  -- a trial entry, Christmas is on the 25th
INSERT INTO hr_holidays (hdate, name) SELECT hdate, name FROM new_hr_holidays ON DUPLICATE KEY UPDATE name = VALUES(name);
""")
        out.write("\nCOMMIT;\n\n-- New records number on from the last one in the new data, not from the trial ones.\n")
        for t in REPLACED + CLEARED:
            if t != "hr_month_locks":
                out.write(f"ALTER TABLE {t} AUTO_INCREMENT = 1;\n")
        out.write("\n" + check_sql("", counts) + "\n\nDROP TABLE new_ready, " + ", ".join([f"new_{t}" for t in REPLACED] + list(import_hr.DDL)) + ";\n")

    # ---- report
    with open(report_path, "a", encoding="utf-8") as f:
        f.write("\n## HR App\n\n| | Rows |\n| --- | ---: |\n" + "".join(f"| {t[7:]} | {len(r):,} |\n" for t, r in hr.rows.items()) + f"| files in the zip | {len(hr.files) - len(failed_files):,} |\n")
        f.write("\n" + "".join(f"- {w}: {n:,}\n" for w, n in hr.warn.most_common()) + "".join(f"- file problem: {x}\n" for x in failed_files))
        f.write(f"\nExport date {a.export_date}. The app bills from the day after.\n")
        if problems:
            f.write("\nMissing from the export:\n\n" + "".join(f"- {p}\n" for p in problems))
        for title, sql in (
            ("Own fleet machines without a category", "SELECT unit_id, model FROM machines WHERE category IS NULL AND hidden = 0 AND ownership = 'own_fleet'"),
            ("Own fleet machine IDs not in the Equip-Inc style (cross rent?)", "SELECT unit_id, model FROM machines WHERE ownership = 'own_fleet' AND hidden = 0 AND unit_id NOT REGEXP '^E[A-Z][0-9]+-'"),
            ("Confirmed jobs started in the 14 days up to the export with no billing line in Glide (the app will not make one for the first period)",
             f"SELECT j.id, m.unit_id, j.start_date FROM rental_jobs j LEFT JOIN machines m ON m.id = j.machine_id WHERE j.status = 'confirmed' AND j.deleted_at IS NULL "
             f"AND j.start_date BETWEEN '{a.export_date}' - INTERVAL 14 DAY AND '{a.export_date}' AND NOT EXISTS (SELECT 1 FROM invoice_lines l WHERE l.job_id = j.id)"),
        ):
            found = rows(sql)
            f.write(f"\n{title}: {len(found)}\n\n" + "".join("- " + " | ".join(str(x) for x in r) + "\n" for r in found))
    print(f"Written to {a.out}")


def check_sql(prefix, tables):
    """A result table for phpMyAdmin: each table's rows against what the export holds."""
    return "SELECT tbl AS data, expected, found, IF(expected = found, 'OK', 'DIFFERENT') AS result FROM (\n" + "\n  UNION ALL ".join(
        f"SELECT tbl, expected, (SELECT COUNT(*) FROM {prefix}{t}) AS found FROM new_ready WHERE tbl = '{t}'" for t in tables) + "\n) c;"


if __name__ == "__main__":
    main()
