# Google Drive for machine documents

Uploaded machine documents (PMA certificate, manuals) are saved in the company Google account's Drive under
`Rental Track / Machines / <machine ID>`. Staff open them through the app, so the Drive itself stays private.

## One-time setup (admin)

1. Sign in to https://console.cloud.google.com with the company Gmail account.
2. Create a project, e.g. "Rental Track".
3. APIs & Services > Library: enable **Google Drive API**.
4. APIs & Services > OAuth consent screen: User type **External**, app name "Rental Track", support email = the company Gmail.
   Scopes: add `.../auth/drive.file` and `email`. Then **Publish app** (In production), so the sign-in does not expire after 7 days.
   (drive.file is not a restricted scope, so no Google review is needed; Google may show "unverified app" once: Advanced > continue.)
5. APIs & Services > Credentials > Create credentials > OAuth client ID > **Web application**.
   Authorised redirect URI: `https://www.boom-lift.com.my/rental/settings/drive/callback`
6. Copy the client ID and secret into `~/rentaltrack/.env` on the server:

       GOOGLE_CLIENT_ID=...
       GOOGLE_CLIENT_SECRET=...

   (Keep these out of chat and email.) If config is cached, run `php artisan config:clear` or delete `bootstrap/cache/config.php`.
7. In the app: Settings > **Google Drive** > Connect Google Drive, choose the company Gmail, allow.

After that, the machine edit page shows **Upload file** for each document.

## Moving the documents out of Glide's storage (update-93)

Settings > Google Drive shows how many files still sit in Glide's storage and moves them while the page is open
(`App\Support\GlideMove`, table `glide_files`). A record's link changes only after its copy is on Drive and has the same
checksum. The table stays as the record of which Glide link became which Drive file. Glide's storage is only read.

Files that no record points to (report photos without a Cloudinary copy, earlier PMA certificates, time off attachments)
are added to the list with SQL made by `scripts/import/glide_extras.py`.

## Nothing is kept only on the server (update-101)

Leave attachments go to `Rental Track / HR / Leave attachments`, report PDFs to the machine's report folder, Home cards to
`Rental Track / Home cards`. `App\Support\ServerFiles` lists what is not on Drive yet; `php artisan files:to-drive` (part of
`backup:daily`) and the button in Settings > Google Drive send it. A leave attachment or selfie is deleted from the server once
Drive has a checked copy. Report PDFs and Home cards also keep a server copy, only to open fast; it is fetched from Drive when missing.

A new kind of file must be added there too, or go to Drive directly.
