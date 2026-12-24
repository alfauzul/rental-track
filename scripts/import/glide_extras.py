"""SQL for files that exist only in Glide's storage and that no record in the app points to (update-93).

    python -I glide_extras.py --service "Service Apps.xlsx" --hr "HR App.xlsx" --out extras.sql

- report photos that never got a Cloudinary copy: added to their report, so the app shows them
- earlier PMA certificates (replaced on the machine since): filed under Machines/<unit>/Earlier PMA certificates
- photos of reports that are not in the export: filed under Other report photos
- time off attachments: filed under HR/Time off attachments (the app has no place for them)

Run after update-93-glide-files.sql. Safe to run twice. The output holds personal data: never commit it.
"""

import argparse
import collections
import json
import re

import openpyxl

HOST = "https://storage.googleapis.com/glide-prod.appspot.com/"
REPORTS = ("BL-Inspection Report", "Boom-Report", "SL-Inspection Report", "Scissor-Report")


def rows(wb, name):
    it = wb[name].iter_rows(values_only=True)
    header = [h.strip() if isinstance(h, str) else h for h in next(it)]
    for r in it:
        out = {}
        for h, v in zip(header, r):
            if isinstance(h, str) and out.get(h) is None:  # some sheets repeat a heading
                out[h] = v
        yield out


def glide(v):
    return isinstance(v, str) and v.startswith(HOST)


def q(v):
    return "NULL" if v is None else "'" + str(v).replace("\\", "\\\\").replace("'", "''") + "'"


def ext(url):
    return "." + url.rsplit(".", 1)[-1].lower()


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--service", required=True)
    ap.add_argument("--hr", required=True)
    ap.add_argument("--out", required=True)
    a = ap.parse_args()
    sv = openpyxl.load_workbook(open(a.service, "rb"), read_only=True, data_only=True)
    hr = openpyxl.load_workbook(open(a.hr, "rb"), read_only=True, data_only=True)

    photos = []
    for sheet in ("Photo", "SL-Photo"):
        for r in rows(sv, sheet):
            for slot in (k for k in r if re.fullmatch(r"[A-G]\d", k)):
                copied = any(re.match(slot + r" Clo?u?dinary", k) and "cloudinary" in str(v) for k, v in r.items())
                if glide(r[slot]) and not copied:
                    photos.append((r.get("Report No"), slot, None, None, r[slot]))
    for sheet, col in (("BL-Photo Add", "Image Cloudinary"), ("SL-Additional Photo", "Cloudinary Image")):
        for r in rows(sv, sheet):
            if glide(r.get("Image")) and "cloudinary" not in str(r.get(col)):
                photos.append((r.get("Report No"), "additional", r.get("Title"), r.get("Description"), r["Image"]))

    current = set()
    for r in rows(sv, "Fleet"):
        current |= {v for v in r.values() if glide(v)}
    certs = collections.defaultdict(list)
    known = set()
    for sheet in REPORTS:
        for r in rows(sv, sheet):
            if r.get("Date"):
                known.add(r.get("Report No."))
            if glide(r.get("PMA Certificate")) and r["PMA Certificate"] not in current and r.get("Equipment ID"):
                certs[r["PMA Certificate"]].append((str(r["Equipment ID"]).strip(), str(r.get("Date") or "")[:10]))
    # Photos of a report that is not in the export (deleted in Glide) are filed on Drive only.
    files = [(["Other report photos"], " - ".join(str(x).strip() for x in (no, title or slot) if x) + ext(url), url) for no, slot, title, _, url in photos if no not in known]
    photos = [p for p in photos if p[0] in known]
    orphans = len(files)
    for url, uses in certs.items():
        unit = collections.Counter(u for u, _ in uses).most_common(1)[0][0]
        dates = sorted(d for u, d in uses if u == unit and d)
        name = f"{unit} - PMA certificate" + (f" (used in reports {dates[0]} to {dates[-1]})" if dates else "")
        files.append((["Machines", unit, "Earlier PMA certificates"], name + ext(url), url))
    for r in rows(hr, "Timeoff"):
        if glide(r.get("Attachment")):
            files.append((["HR", "Time off attachments"], f"{r.get('Name')} - {str(r.get('From'))[:10]}" + ext(r["Attachment"]), r["Attachment"]))

    with open(a.out, "w", encoding="utf-8") as f:
        f.write("-- Files kept only in Glide: report photos without a copy, earlier PMA certificates, time off attachments.\n")
        for no, slot, title, desc, url in photos:
            other = "" if slot == "additional" else f" OR (p.report_id = r.id AND p.slot = {q(slot)})"
            f.write(f"INSERT INTO photos (report_id, slot, title, description, source_url) SELECT r.id, {q(slot)}, {q(title)}, {q(desc)}, {q(url)} "
                    f"FROM inspection_reports r WHERE r.report_no = {q(no)} AND NOT EXISTS (SELECT 1 FROM photos p WHERE p.source_url = {q(url)}{other});\n")
        if files:
            f.write("INSERT IGNORE INTO glide_files (url, folder, name) VALUES\n" + ",\n".join(
                f"  ({q(u)}, {q(json.dumps(folder, ensure_ascii=False))}, {q(name)})" for folder, name, u in files) + ";\n")
    print(len(photos), "report photos,", orphans, "photos of reports not in the export,", len(certs), "earlier PMA certificates,",
          len(files) - len(certs) - orphans, "time off attachments")


if __name__ == "__main__":
    main()
