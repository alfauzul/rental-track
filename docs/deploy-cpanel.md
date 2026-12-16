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
| `ADMIN_SETUP_KEY` | A long random phrase, used once in step 6, then deleted |
| `MAIL_HOST`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS` | Needed from Phase 3 (invoice summary emails): a mailbox created in this cPanel, such as `rentaltrack@boom-lift.com.my` (**Email Accounts > Connect Devices** shows the SMTP host and port). Turn on **Email Deliverability** (SPF and DKIM) for the domain so the emails do not land in spam. |

Make sure `rentaltrack/storage` and `rentaltrack/bootstrap/cache` are writable (permission 755 is normal on cPanel).

## 5. Scheduled jobs (from Phase 3)

**Advanced > Cron Jobs**, every 5 minutes:

```
/usr/local/bin/php /home/CPANELUSER/rentaltrack/artisan schedule:run >> /dev/null 2>&1
```

This sends the daily invoice summary to accounts and the service-due alerts once those are built.

## 6. First sign-in

1. Open https://www.boom-lift.com.my/rental/setup. Enter the `ADMIN_SETUP_KEY`, an admin's email from the staff list, and the password you want.
2. Sign in at https://www.boom-lift.com.my/rental with that email and password.
3. Delete the `ADMIN_SETUP_KEY` line from `.env`. (The setup page also closes by itself once an admin has a password.)
4. For each person: **Profile > Manage team access > the person > Create temporary password**. The app shows a 10-character password once; pass it on in person or by WhatsApp. At first sign-in they must choose their own (at least 8 characters, letters and numbers).
5. Forgotten passwords: an admin presses **Reset password** on that person's page. Their old password stops working and any open sign-ins end.

## Updating later

Build a new zip, upload it, and extract it in the same home folder over the old files (your `.env` and `storage` are kept). If a release changes the database, it comes with a small `.sql` file to run in phpMyAdmin.
