<?php

use App\Billing\Billing;
use App\Billing\DailySummary;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Every morning (Plesk scheduled task at 8:00 AM): make the day's billing lines, then email accounts.
Artisan::command('billing:daily {--no-email : Only make the billing lines}', function () {
    $added = Billing::syncAll();
    Cache::put('billing-sync:'.today()->toDateString(), true, now()->endOfDay());
    $this->info("Billing lines added: $added");
    if (! $this->option('no-email')) {
        $sent = DailySummary::send();
        $this->info($sent ? "Invoice summary sent to $sent people." : 'No summary sent (nothing to invoice, or nobody to send to).');
    }
})->purpose('Make today\'s billing lines and send the Invoice Summary for Today email');
