# Rental Track

One app for rental jobs, MOB/DEMOB, service and accounts at Equip-Inc. It replaces two Glide apps: **Rental Track** and **Service Application**.

The migration plan, data model and billing rules are in the project's plan document.

## Stack

- **Database, logins and access rules:** Supabase (Postgres)
- **Web app:** Next.js, phone-first (comes next in Phase 1)
- **Hosting:** Vercel
- **Photos:** Google Drive, through one company account connected once by an admin

## Layout

| Path | What it is |
| --- | --- |
| `supabase/migrations/0001_schema.sql` | Tables, access levels per role and module, row-level security, the invoice stage view, the service-due view, and the rule that blocks booking a machine that is overdue for service |
| `scripts/import/import_glide.py` | One-off import of the two Glide spreadsheets, with a check report |
| `docs/import-check-2026-12-16.md` | Result of a test import of the 16 Dec 2026 exports |

## Access levels

Each user has a role (admin, sales, accounts, logistics, service, view only). The role fills in the default access for each module (rental, MOB/DEMOB, service, accounts, back charge, master data, reports). An admin can then set any module to none, view or edit for that user. See `role_defaults` and `staff_access` in the schema.

## Running the import

```bash
pip install -r scripts/import/requirements.txt
python -I scripts/import/import_glide.py \
  --rental "Rental Tracking v3.xlsx" \
  --service "Service Apps.xlsx" \
  --db "$DATABASE_URL" \
  --report import_report.md
```

Run it against an empty database that has the migration applied. Rows deleted in Glide come across with `deleted_at` set, so history is kept. Photos are imported as Cloudinary links. A separate script copies them to Google Drive (Phase 4).
