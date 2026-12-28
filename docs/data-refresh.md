# Replacing all records with a fresh Glide export

`scripts/import/build_refresh.py` turns the Glide spreadsheets ("Rental Tracking v3.xlsx", "Service Apps.xlsx", "HR App.xlsx") into
two SQL files for phpMyAdmin and a zip of HR attachments and selfies. It works on a scratch database on a PC and never connects to the live server.

```
python -I scripts/import/build_refresh.py --rental "Rental Tracking v3.xlsx" --service "Service Apps.xlsx" \
    --hr "HR App.xlsx" --export-date 2026-12-28 --db "mysql://user:password@localhost:3306/rt_refresh" --out ~/refresh
```

It stops if a sheet or column the importer reads is missing, or if a table was added that nobody decided on
(lists at the top of the script). Read `refresh-report.md` before handing the files over. The output holds
personal data: never commit it.

On the server, with nobody using the app and Glide no longer used since the export:

1. phpMyAdmin > database rentaltrack > Export > Go. Keep the file: it is the only way back.
2. Import `1-load-new-data.sql.gz`. Every row of the result must say OK. The live records are not touched yet.
   "hr_person_without_account" must be empty.
3. Extract `2-hr-files.zip` in the folder that holds `rentaltrack/`.
4. Import `3-switch-over.sql`. It clears the old records and moves the new ones in, or changes nothing if it fails.

What happens to each kind of data:

| | |
| --- | --- |
| Replaced from Glide | clients, machines, rental rates, drivers, vehicles, rental jobs, MOB/DEMOB, MMHE steps, invoices, payments, credit notes, backcharges, service calls, workshop tasks, service reports |
| Replaced from the HR App | attendance, leave, time off, timesheets, leave figures for 2024 to 2026; holidays are added |
| Cleared, left empty | workshop task updates, notifications, HR month locks, HR change log |
| Kept | staff accounts and access, all settings, Google Drive connection, HR staff details (supervisor, work time, join date), activity types |
| Kept per machine ID | machine category |

Billing: `last_alert_date` is set to the export date on every imported job, so the app bills only periods that start
after the export. `BILLING_START_DATE` in `.env` does not need changing. Files on Google Drive are not touched.

After a refresh, run `scripts/import/report_fixes.py` on the same "Service Apps.xlsx" and import its SQL: it adds the service report
answers the importer leaves out (update-120). The PDFs of reports that came without one are made from those answers.
