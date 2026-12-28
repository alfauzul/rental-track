# Rental Track

One app for rental jobs, MOB/DEMOB, service and accounts at Equip-Inc. It replaces two Glide apps: **Rental Track** and **Service Application**.

The migration plan, data model and billing rules are in the project's plan document.

## Stack

- **Database:** MySQL (or MariaDB) on the Exabytes cPanel hosting
- **Web app:** Laravel 12 (PHP 8.2, to match the server), phone-first, plain Blade pages and CSS (no Node build step)
- **Hosting:** Exabytes shared cPanel hosting (PHP only), served at https://www.boom-lift.com.my/rental. Scheduled jobs run from cPanel Cron Jobs.
- **Sign-in:** work email and password. First sign-in (and a forgotten password) is by "Forgot your password?", which emails a link through the cPanel mailbox. Admins can also give a temporary password
- **Photos:** Google Drive, through one company account connected once by an admin (Phase 4)

## Layout

| Path | What it is |
| --- | --- |
| `database/schema.sql` | All tables, access levels per role and module, the invoice stage view, the service-due view, fleet and today counts, and the trigger that blocks booking a machine that is overdue for service |
| `web/` | The Laravel app |
| `scripts/import/import_glide.py` | One-off import of the two Glide spreadsheets into MySQL, with a check report |
| `scripts/deploy/build-cpanel-zip.sh` | Builds the zip to upload through cPanel |
| `docs/deploy-cpanel.md` | Step-by-step setup on the Exabytes server |
| `docs/import-check-2026-12-16.md` | Result of a test import of the 16 Dec 2026 exports |

## Access levels

Each user has a role (admin, sales, accounts, logistics, service, view only). The role fills in the default access for each module (rental, MOB/DEMOB, service, accounts, back charge, master data, reports); admins change these defaults in Settings > Access level. In HR Admin > Staff (Settings > Staff for admins without HR Admin Edit) an admin gives a person the default or customized levels. HR Admin is only set person by person. Rates, amounts and Analysis show only to people with Accounts access (view or edit), whatever their other levels: see `web/app/Support/Money.php`. See `role_defaults` and `staff_access` in the schema and `web/app/Support/Access.php`. Icons, buttons and links show only to people who can open the page behind them: use `@opens`, `@href` and `@rowhref` (see `web/app/Support/Access.php`), and `HiddenWithoutAccessTest` checks every page at every level.

## Running the import

```bash
pip install -r scripts/import/requirements.txt
python -I scripts/import/import_glide.py \
  --rental "Rental Tracking v3.xlsx" \
  --service "Service Apps.xlsx" \
  --db "mysql://user:password@localhost:3306/rental_track" \
  --report import_report.md
```

Run it against an empty database created from `database/schema.sql`. Rows deleted in Glide come across with `deleted_at` set, so history is kept. Photos are imported as Cloudinary links. A separate script copies them to Google Drive (Phase 4).

## Working on the app locally

```bash
cd web
composer install
cp .env.example .env && php artisan key:generate   # then set DB_* and MAIL_*
php artisan serve
```

Tests need a MySQL database named `rt_test` created from `database/schema.sql`:

```bash
mysql -e "create database rt_test character set utf8mb4 collate utf8mb4_unicode_ci"
mysql rt_test < database/schema.sql
cd web && php artisan test
```
