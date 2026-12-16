# Setting up Rental Track on the Exabytes cPanel server

Shared cPanel hosting has no SSH or Composer, so the app is uploaded as a ready-made zip. Each step below is done in cPanel.

## 1. PHP version

**Software > Select PHP Version**: choose **PHP 8.3** (or newer). Make sure these extensions are ticked: `pdo_mysql`, `mbstring`, `openssl`, `fileinfo`, `tokenizer`, `xml`, `ctype`, `curl`, `intl`, `zip`.

## 2. Database

1. **Databases > MySQL Databases**: create a database (for example `cpaneluser_rentaltrack`) and a user, and add the user to the database with **All privileges**.
2. **phpMyAdmin**: open the new database, go to **Import**, and import `schema.sql` (it is inside the zip, and in `database/schema.sql` in the repository).
3. Import the Glide data. The simplest way: run the import script on a PC against a local MySQL, export that database with `mysqldump --routines --triggers`, gzip it, and import the `.sql.gz` in phpMyAdmin. (Or allow your PC's IP under **Remote MySQL** and point the script straight at the server.)

If phpMyAdmin refuses the two `CREATE TRIGGER` statements because of a SUPER privilege message, ask Exabytes support to create them, or skip them for now: the rental job screen (Phase 2) will also check the overdue-service rule before saving.

## 3. Upload the app

1. Build the zip on a PC with PHP 8.3 and Composer: `scripts/deploy/build-cpanel-zip.sh` (it makes `rental-track-cpanel.zip`, about 27 MB).
2. **Files > File Manager**: upload the zip to your home folder (not `public_html`) and extract it. You get `~/rentaltrack`.
3. **Domains**: create a subdomain such as `rental.equip-inc.com` and set its **document root** to `rentaltrack/public`. This keeps the app's code and `.env` outside the web folder.
4. Turn on **SSL/TLS Status > Run AutoSSL** for the subdomain.

## 4. Settings file

In File Manager, copy `rentaltrack/.env.example` to `rentaltrack/.env` and fill in:

| Setting | Value |
| --- | --- |
| `APP_ENV` / `APP_DEBUG` | `production` / `false` |
| `APP_KEY` | Generated once (ask Claude, or run `php artisan key:generate --show` on a PC) |
| `APP_URL` | `https://rental.equip-inc.com` |
| `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | From step 2 |
| `MAIL_HOST`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS` | A cPanel mailbox such as `rentaltrack@equip-inc.com` (**Email Accounts > Connect Devices** shows the SMTP host and port) |

Make sure `rentaltrack/storage` and `rentaltrack/bootstrap/cache` are writable (permission 755 is normal on cPanel).

## 5. Scheduled jobs (from Phase 3)

**Advanced > Cron Jobs**, every 5 minutes:

```
/usr/local/bin/php /home/CPANELUSER/rentaltrack/artisan schedule:run >> /dev/null 2>&1
```

This sends the daily invoice summary to accounts and the service-due alerts once those are built.

## 6. First sign-in

Open the subdomain, enter an admin's email from the staff list, and use the emailed link. Admins then set everyone's access under **Profile > Manage team access**.

## Updating later

Build a new zip, upload it, and extract it over `~/rentaltrack` (your `.env` and `storage` are kept). If a release changes the database, it comes with a small `.sql` file to run in phpMyAdmin.
