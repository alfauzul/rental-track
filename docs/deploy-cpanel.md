# Setting up Rental Track on the Exabytes cPanel server

Shared cPanel hosting has no SSH or Composer, so the app is uploaded as a ready-made zip. Each step below is done in cPanel.

## 1. PHP version

**Software > Select PHP Version**: keep **PHP 8.2** (the server has 8.2.6; the app is built for 8.2 or newer). Make sure these extensions are ticked: `pdo_mysql`, `mbstring`, `openssl`, `fileinfo`, `tokenizer`, `xml`, `ctype`, `curl`, `intl`, `zip`.

## 2. Database

1. **Databases > MySQL Databases**: create a database (for example `cpaneluser_rentaltrack`) and a user, and add the user to the database with **All privileges**.
2. **phpMyAdmin**: open the new database, go to **Import**, and import `schema.sql` (it is inside the zip, and in `database/schema.sql` in the repository).
3. Import the Glide data. The simplest way: run the import script on a PC against a local MySQL, export that database with `mysqldump --routines --triggers`, gzip it, and import the `.sql.gz` in phpMyAdmin. (Or allow your PC's IP under **Remote MySQL** and point the script straight at the server.)

If phpMyAdmin refuses the two `CREATE TRIGGER` statements because of a SUPER privilege message, ask Exabytes support to create them, or skip them for now: the rental job screen (Phase 2) will also check the overdue-service rule before saving.

## 3. Upload the app

The app is served at **https://www.boom-lift.com.my/rental**. The existing website in `public_html` is not touched: the app only adds a `rental` folder inside it.

1. Build the zip on a PC with PHP 8.2+ and Composer: `scripts/deploy/build-cpanel-zip.sh` (it makes `rental-track-cpanel.zip`, about 26 MB).
2. **Files > File Manager**: open your home folder (the one that holds `public_html`, not `public_html` itself), upload the zip there and extract it. You get:
   - `rentaltrack/`: the app code, settings and libraries. It sits outside the website, so nobody can download it.
   - `public_html/rental/`: the small web entry point (`index.php`, `.htaccess`, `css`). Its `index.php` loads the app from `../../rentaltrack`.
3. The site already has SSL, so nothing else is needed for https.

## 4. Settings file

In File Manager, copy `rentaltrack/.env.example` to `rentaltrack/.env` and fill in:

| Setting | Value |
| --- | --- |
| `APP_ENV` / `APP_DEBUG` | `production` / `false` |
| `APP_KEY` | Generated once (ask Claude, or run `php artisan key:generate --show` on a PC) |
| `APP_URL` | `https://www.boom-lift.com.my/rental` |
| `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | From step 2 |
| `MAIL_HOST`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS` | Needed for sign-in ("Forgot your password?" emails) and later the invoice summary: a mailbox created in this cPanel, such as `noreply@boom-lift.com.my` (**Email Accounts > Connect Devices** shows the SMTP host and port). Turn on **Email Deliverability** (SPF and DKIM) for the domain so the emails do not land in spam. |

Make sure `rentaltrack/storage` and `rentaltrack/bootstrap/cache` are writable (permission 755 is normal on cPanel).

## 5. Scheduled jobs (from Phase 3)

Two tasks: `billing:daily` at 8:00 AM and `backup:daily` at 12 midnight (Malaysia time). The first makes the day's billing lines, then emails
the "To invoice" list to accounts (entries of new jobs, extensions and manually added invoices are also emailed at once).

Plesk: **Websites & Domains > Scheduled Tasks > Add Task**
- Task type: **Run a PHP script**
- Script path: `/home/boom-lift.com.my/rentaltrack/artisan`, arguments: `billing:daily`
- PHP version: 8.2
- Run: Daily, at 08:00 (check the panel's time zone)
- Notify: on errors only

Command form (cPanel cron, or if the panel asks for a command):

```
php /home/boom-lift.com.my/rentaltrack/artisan billing:daily
```

If the task has not run yet, opening Home or Invoices as an accounts person makes the day's lines anyway, and from 8:15 sends the To invoice list too;
the other 8 AM emails need the task.

Add a second task the same way, arguments `backup:daily`, daily at 00:00. It saves the backup to Google Drive (folder Rental Track / Backups, 3 newest days): the whole
database as .sql.gz and Excel files per part of the business. The 8 AM task tries again if there is no backup of that day yet. Settings > Backup shows the last one. To restore, import the
"Database <date>.sql.gz" file in phpMyAdmin; it replaces all records. Code: `web/app/Backup`. A new table is in the database
backup by itself; for Excel, add it to `ExcelExport::books()`.

## 6. First sign-in

Everyone, admins included, signs in the first time the same way:

1. Open https://www.boom-lift.com.my/rental and tap **Forgot your password?**
2. Enter your work email. If it is on the staff list (and the person is active), the app emails a "Set my password" link. The page shows the same message either way, so it does not reveal who is on the list.
3. The link works once, for 60 minutes. Choose a password (at least 8 characters, letters and numbers), then sign in.

A forgotten password works the same way. Before telling staff, send yourself one link to check the email arrives and is not in spam.

Backup for anyone who cannot get the email: an admin opens **Profile > Manage team access > the person > Create temporary password**. The app shows it once; pass it on in person. The person must choose their own password at first sign-in.

## Updating later

Build a new zip, upload it, and extract it in the same home folder over the old files (your `.env` and `storage` are kept). If a release changes the database, it comes with a small `.sql` file to run in phpMyAdmin.
