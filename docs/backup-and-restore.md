# Rental Track Revision 1: backup and restore guide

Revision 1 is the app as of 25 December 2026, with every update up to 99. Keep the whole package on your computer and on a second place, such as an external drive. It contains staff records and medical certificates, so do not share it.

## Part A. Save these three things from the server now

The package holds the app, but only your server has the live records, passwords and uploads. Without these three files, a restore goes back to the data of 25 December, 7:40 am. Put them in the folder `0-MY-SERVER-FILES`.

**1. The database** (repeat this often, it changes every day)

1. Open phpMyAdmin and click the database `rentaltrack` on the left.
2. Click **Export**, choose **Quick** and **SQL**, then **Export** (or **Go**).
3. Check that the downloaded `.sql` file is several MB, not empty.

**2. The settings file** (once, and again if you change it)

1. Plesk > **File Manager** > folder `rentaltrack` (next to `httpdocs`).
2. Download the file `.env`. It holds the database and email passwords, the Google connection and the app key. Never send it by chat or email.

**3. The uploaded files** (monthly is enough)

1. Plesk > **File Manager** > `rentaltrack` > `storage`.
2. Tick the folder `app`, then **Archive** > **Add to Archive**, and name it `storage-app.zip`.
3. Download the zip, then delete it from the server.

These are the HR attachments and clock-in photos, Home card pictures and report PDFs. Machine documents and new service photos are on Google Drive, older report photos are on Cloudinary, and documents not moved yet are in Glide. None of those are in this package.

Your company website in `httpdocs` (everything except the `rental` folder) is not part of this package either.

## Part B. Restore the app

Use this if the site is broken or you move to a new server. If the old server still opens, save the three files of Part A first, even if you saved them before.

1. **PHP.** In Plesk, set the site to PHP 8.2 with these extensions on: pdo_mysql, mbstring, openssl, fileinfo, tokenizer, xml, ctype, curl, intl, zip, gd.
2. **Old folders.** If `rentaltrack` and `httpdocs/rental` still exist, rename them to `rentaltrack-old` and `httpdocs/rental-old`. Do not delete them until the restore works.
3. **App.** In File Manager, open the home folder (the one that holds `httpdocs`). Upload `1-app/rental-track-app-revision-1.zip` and extract it there. You get `rentaltrack` and `httpdocs/rental`.
4. **Empty database.** In Plesk > Databases, create a new, empty database and a user for it. Use the same user name as before if you can.
5. **Records.** In phpMyAdmin, open the new database and **Import** your latest database export (Part A, 1). If you have none, import `2-database/fallback-data-2026-12-25.sql.gz` instead.
6. **Update 93.** In the same database, import `2-database/update-93-glide-to-drive.sql`. Both lines must say OK. It is safe to import even if update 93 was installed before.
7. **Settings.** Upload your saved `.env` into `rentaltrack`. If the database name, user or password is new, change `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD` in it. If you have no saved `.env`, upload `4-settings/env-template.txt`, rename it to `.env` and fill in every `CHANGE_ME`.
8. **Uploaded files.** Upload your `storage-app.zip` into `rentaltrack/storage` and extract it there, so that you get `rentaltrack/storage/app`. If you have none, extract `3-hr-files/hr-files.zip` in the home folder instead. Delete the zip from the server afterwards.
9. **Daily task.** Plesk > Scheduled Tasks > Add Task > Run a PHP script: `rentaltrack/artisan`, arguments `billing:daily`, PHP 8.2, daily at 08:00 Malaysia time.
10. **Check.** Open https://www.boom-lift.com.my/rental, sign in, and look at a few jobs, invoices and one report PDF.

If you installed updates after Revision 1, install them again after step 10, in number order, zip files only. Your database export already holds their database changes. If you used the fallback data, run their SQL files too.

### If you used the fallback data

- Entries made in the app after 25 December, 7:40 am are missing.
- Everyone sets a new password with **Forgot your password?**, so email must work first.
- Sign in with your equip-inc.com account first: it is an admin there, and your Gmail account is not. Staff access goes back to the starting levels, and favourites, menus, Home cards and email settings go back to the defaults. Check Settings and HR Admin > Staff.
- An admin connects Google Drive again in Settings > Google Drive.
- Documents moved from Glide to Google Drive point to Glide again.

### If something goes wrong

- **A page shows "500 Server Error":** the last lines of `rentaltrack/storage/logs/laravel.log` say why. Most often it is a wrong database name or password in `.env`.
- **Import stops with "Access denied" or "SUPER privilege":** the export names the old database user. Create the database user with the same name as before, and import again into an empty database.
- **Import says the file is too large:** put the `.sql` file in a zip and import the zip, or use Plesk > Databases > Import Dump.
- **Pages look old:** delete the `.php` files in `rentaltrack/storage/framework/views` and refresh with Ctrl+F5.

## What is in the package

| Folder | What it is |
| --- | --- |
| `0-MY-SERVER-FILES` | Empty. Put your database export, `.env` and `storage-app.zip` here |
| `1-app` | The complete app, ready to upload |
| `2-database` | The records as of 25 December, 7:40 am, and the SQL of update 93 |
| `3-hr-files` | HR attachments and clock-in photos loaded on 25 December |
| `4-settings` | A settings file to fill in, without passwords |
| `5-source-code` | The source code with its full history, for a developer |
| `6-extras` | Home card pictures, user guide pictures, Google Drive setup |
