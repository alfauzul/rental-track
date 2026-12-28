#!/usr/bin/env python3
"""
SQL for what the Glide import left out of the service reports (update-120), needed for their PDFs.

    python -I scripts/import/report_fixes.py --service "Service Apps.xlsx" --out update-120-old-report-answers.sql

1. "Genaral Items Available" (scissor lifts, older boom reports; Glide's own spelling) was skipped.
2. Three boom function tests exist for the ground AND the platform control under the same column name; only the platform
   answer was kept and shown for both. Where the two differ, each answer gets its own panel.
3. The first reports in the "Scissor-Report" sheet have their checklist and photos in the report row itself.
4. Battery readings lost their number.
5. The PMA expiry date Glide kept with each report (the machine's date has moved on since).

Reports are found by report number, and only when nobody changed them in the app (updated_at is empty): safe to run again.
The output holds no personal data, only answers and dates.
"""
import argparse
import collections
import re

import openpyxl

CHECK = {"✓": "pass", "✕": "fail", "NA": "na"}
TWICE = ["Test Emergency Stop", "Test Machine Function & Descent Alarm", "Test Emergency Controls"]
MAIN = ["BL-Inspection Report", "Boom-Report", "SL-Inspection Report", "Scissor-Report"]  # newest first, as in import_glide.py


def s(v):
    v = re.sub(r"\s+", " ", str(v)).strip() if v is not None else ""
    return v or None


def q(v):
    return "NULL" if v is None else "'" + str(v).replace("\\", "\\\\").replace("'", "''") + "'"


def rows(wb, name):
    raw = list(wb[name].iter_rows(values_only=True))
    head = [s(h) for h in raw[0]]
    return head, [list(r) + [None] * (len(head) - len(r)) for r in raw[1:]]


def number(v):
    try:
        return float(v)
    except (TypeError, ValueError):
        return None


def build(wb):
    main = {}
    for name in MAIN:
        head, body = rows(wb, name)
        k, date = head.index("Report No."), head.index("Date")
        for r in body:
            if s(r[k]) and r[date] and s(r[k]) not in main:
                main[s(r[k])] = (name, head, r)

    general, expiry = collections.defaultdict(list), collections.defaultdict(list)
    answers, photos, volts, cca = [], [], collections.defaultdict(dict), {}
    split = {}

    for no, (name, head, r) in main.items():
        for label in ("Genaral Items Available", "General Items Available"):
            if label in head and s(r[head.index(label)]) in ("Yes", "No", "N/A"):
                general[s(r[head.index(label)])].append(no)
        exp = r[head.index("PMA Expiry")]
        if hasattr(exp, "strftime"):
            expiry[exp.strftime("%Y-%m-%d")].append(no)
        if name != "Scissor-Report":
            continue
        first = next(i for i, h in enumerate(head) if h and h.startswith("Engine : oil leak"))
        photos += [(no, h, s(r[i])) for i, h in enumerate(head) if re.fullmatch(r"[A-G]\d", h or "") and (s(r[i]) or "").startswith("http")]
        section = "pre_operational"
        for i in range(first, head.index("A1")):
            item, v = head[i], s(r[i])
            if item == "Test Emergency Stop":
                section = "function_test"
            elif item.startswith("Check/Replace Medium"):
                section = "service_maintenance"
            if v is None or v == "Not Applicable":
                continue
            if item == "Battery Voltage":
                volts[no]["Battery Total Voltage"] = number(v)
            elif item == "Battery CCA":
                cca[no] = v
            else:
                answers.append((no, section, item, CHECK.get(v), None if v in CHECK else v))

    head, body = rows(wb, "Function Test")
    k = head.index("Report Num")
    seen = collections.defaultdict(dict)
    for r in body:
        for item in TWICE:
            for panel, i in zip(("Ground Control", "Platform Control"), [i for i, h in enumerate(head) if h == item]):
                if s(r[k]) in main and s(r[i]) not in (None, "Not Applicable"):
                    seen[(s(r[k]), item)][panel] = s(r[i])
    for (no, item), v in seen.items():
        if v.get("Ground Control") != v.get("Platform Control"):
            split[(no, item)] = v

    for name in ("Battery-Boom Lift", "Battery-Scissor Lift"):
        for r in rows(wb, name)[1]:
            no, count, label, v = s(r[0]), number(r[1]), s(r[5]) or "Battery", number(r[6])
            if no not in main or v is None or s(r[2]) not in (None, "False"):
                continue
            if "CCA" in label:
                cca[no] = f"{v:g}"
            elif "Total" in label:
                volts[no]["Battery Total Voltage"] = v
            elif count:
                volts[no][f"Battery {count:g}"] = v
    return general, expiry, answers, photos, split, volts, cca


def lists(numbers, size=400):
    for i in range(0, len(numbers), size):
        yield ", ".join(q(n) for n in numbers[i:i + size])


def main():
    p = argparse.ArgumentParser()
    p.add_argument("--service", required=True)
    p.add_argument("--out", required=True)
    a = p.parse_args()
    general, expiry, answers, photos, split, volts, cca = build(openpyxl.load_workbook(a.service, read_only=True, data_only=True))
    old = "r.status = 'completed' AND r.updated_at IS NULL"
    out = ["-- update-120: answers of old (Glide) service reports that the import left out, needed for their PDFs.",
           "-- Run in phpMyAdmin on the rentaltrack database. Safe to run again. Reports changed in the app are not touched.",
           "SET NAMES utf8mb4;", "",
           "-- PMA expiry date as recorded with the report (the machine's own date moves on).",
           "SET @add = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE inspection_reports ADD COLUMN pma_expiry DATE NULL AFTER mob_demob', 'DO 0') "
           "FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'inspection_reports' AND column_name = 'pma_expiry');",
           "PREPARE s FROM @add;", "EXECUTE s;", "DEALLOCATE PREPARE s;", "START TRANSACTION;"]
    for day, nos in sorted(expiry.items()):
        out += [f"UPDATE inspection_reports r SET r.pma_expiry = '{day}' WHERE {old} AND r.report_no IN ({x});" for x in lists(nos)]
    out += ["", "-- General items available"]
    for v, nos in sorted(general.items()):
        out += ["UPDATE inspection_reports r SET r.general_checks = JSON_SET(COALESCE(r.general_checks, '{}'), '$.\"General Items Available\"', "
                f"{q(v)}) WHERE {old} AND r.report_no IN ({x});" for x in lists(nos)]
    out += ["", "-- Function tests with a different answer on the ground and the platform control"]
    for (no, item), v in sorted(split.items()):
        # The kept answer moves to the platform control; the ground control gets its own.
        keys = ", ".join(q(x) for x in (item, "Ground Control: " + item, "Platform Control: " + item))
        out.append(f"DELETE a FROM checklist_answers a JOIN inspection_reports r ON r.id = a.report_id WHERE {old} AND r.report_no = {q(no)} "
                   f"AND a.section = 'function_test' AND a.item IN ({keys});")
        for panel, x in sorted(v.items()):
            out.append(insert(no, "function_test", f"{panel}: {item}", CHECK.get(x), None if x in CHECK else x, old))
    out += ["", "-- Checklists kept in the report row"]
    out += [insert(*x, old) for x in answers]
    out += [f"INSERT INTO photos (report_id, slot, source_url) SELECT r.id, {q(slot)}, {q(url)} FROM inspection_reports r WHERE {old} "
            f"AND r.report_no = {q(no)} AND NOT EXISTS (SELECT 1 FROM photos p WHERE p.report_id = r.id AND p.slot = {q(slot)});" for no, slot, url in photos]
    out += ["", "-- Battery readings with their number"]
    for no, v in sorted(volts.items()):
        out.append(f"DELETE b FROM battery_readings b JOIN inspection_reports r ON r.id = b.report_id WHERE {old} AND r.report_no = {q(no)};")
        out += [f"INSERT INTO battery_readings (report_id, label, voltage) SELECT r.id, {q(k)}, {x} FROM inspection_reports r WHERE {old} AND r.report_no = {q(no)};"
                for k, x in v.items() if x is not None]
    out += [insert(no, "pre_operational", "Battery CCA", None, v, old) for no, v in sorted(cca.items())]
    out += ["COMMIT;", "", "SELECT COUNT(*) AS old_reports, SUM(pma_expiry IS NOT NULL) AS with_pma_expiry,",
            "  SUM(general_checks LIKE '%General Items Available%') AS with_general_items FROM inspection_reports WHERE status = 'completed' AND updated_at IS NULL;"]
    with open(a.out, "w", encoding="utf-8") as f:
        f.write("\n".join(out) + "\n")
    print({"pma expiry": sum(map(len, expiry.values())), "general": {k: len(v) for k, v in general.items()}, "split": len(split),
           "split reports": len({k[0] for k in split}), "row answers": collections.Counter(x[0] for x in answers), "photos": len(photos), "volts": dict(volts), "cca": cca})


def insert(no, section, item, result, value, old):
    return (f"INSERT INTO checklist_answers (report_id, section, item, result, value) SELECT r.id, {q(section)}, {q(item)}, {q(result)}, {q(value)} "
            f"FROM inspection_reports r WHERE {old} AND r.report_no = {q(no)} AND NOT EXISTS (SELECT 1 FROM checklist_answers a "
            f"WHERE a.report_id = r.id AND a.section = {q(section)} AND a.item = {q(item)});")


if __name__ == "__main__":
    main()
