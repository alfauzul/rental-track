<?php

use App\Backup\Backup;
use App\Billing\Billing;
use App\Billing\DailySummary;
use App\Billing\MonthlySummary;
use App\Support\GoogleDrive;
use App\Support\ServerFiles;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Every morning (Plesk scheduled task at 8:00 AM): make the day's billing lines, the PMA expiry alerts, then the emails
// that Settings > Email notifications has switched on: the PMA list, the To invoice email if there are new entries, and on the 1st the monthly summary.
// Then the backup to Google Drive, if the one at midnight did not work: see backup:daily below.
Artisan::command('billing:daily {--no-email : Only make the billing lines} {--monthly : Send the monthly summary today too}', function () {
    try {
        $added = Billing::syncAll();
        Cache::put(Billing::dayKey(), true, now()->endOfDay());
        $this->info("Billing lines added: $added");
        // Notifications (update-47): PMA countdown alerts for the next 7 days, sent once a day.
        $pma = \App\Support\Notify::daily();
        \App\Support\Notify::flush();
        $this->info("PMA expiry alerts: $pma machine(s)");
        if ($this->option('no-email')) {
            DailySummary::skip();

            return 0;
        }
        if ($pma) { // 0 when the alerts already went out today, so the email goes once a day too
            $this->info('PMA expiry email sent to '.\App\Support\EmailNotices::pmaExpiring().' people.');
        }
        $sent = DailySummary::sendNew();
        $this->info($sent ? "To invoice email sent to $sent people." : 'No To invoice email sent (switched off, no new entries, or nobody to send to).');
        if (today()->day === 1 || $this->option('monthly')) {
            $sent = MonthlySummary::send();
            $this->info($sent ? "Monthly summary sent to $sent people." : 'No monthly summary sent (switched off or no addresses).');
        }
    } finally { // last, and also when something above went wrong
        $backup = $this->option('no-email') ? 0 : $this->call('backup:daily');
    }

    return $backup; // a failed backup shows as a failed task in Plesk
})->purpose('Make today\'s billing lines and send the invoice summary emails');

// Files that Google Drive did not take when they were made (update-101). Runs with backup:daily.
Artisan::command('files:to-drive', function () {
    try {
        $done = ServerFiles::sendAll(300);
        $this->info("Files moved to Google Drive: {$done['sent']}, still on the server: {$done['left']}");
        array_map(fn ($p) => $this->warn($p), $done['problems']);
    } catch (\Throwable $e) {
        report($e);
        $this->warn('Files not moved: '.$e->getMessage());
    }

    return 0;
})->purpose('Move files that are only on the server to Google Drive');

// The daily backup to Google Drive (update-100): its own Plesk scheduled task at 12 midnight (zul 25 Dec). The 8 AM task above
// starts it too, whatever happened to the emails; that does nothing when the midnight backup is there.
Artisan::command('backup:daily {--again : Also when there is a backup of today already}', function () {
    if (! GoogleDrive::connected()) {
        $this->info('No backup: Google Drive is not connected.');

        return 0;
    }
    $this->call('files:to-drive'); // also when the backup is there already; its problems never stop the backup
    if (Backup::doneToday() && ! $this->option('again')) {
        $this->info('Today\'s backup is on Google Drive already.');

        return 0;
    }
    try {
        Backup::run();
    } catch (\Throwable $e) {
        report($e);
        $this->error('Backup failed: '.$e->getMessage());

        return 1;
    }
    $this->info('Backup saved to Google Drive.');

    return 0;
})->purpose('Save the database and Excel files to Google Drive');
