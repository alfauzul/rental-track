<?php

namespace App\Billing;

use App\Mail\InvoiceSummary;
use App\Models\InvoiceLine;
use App\Models\Staff;
use App\Support\Access;
use App\Support\Settings;
use Illuminate\Support\Facades\Mail;

/** The 8 AM "Invoice Summary for Today" email to accounts (replaces the Glide Apps Script email). */
class DailySummary
{
    /**
     * Who gets it: the list an admin set under Settings > Account settings. Before anything is saved there,
     * BILLING_SUMMARY_TO from .env, else every active person with Edit access to Accounts.
     *
     * @return list<string>
     */
    public static function recipients(): array
    {
        $saved = Settings::get('invoice_daily_to');
        if ($saved !== null) {
            return Settings::emails($saved);
        }
        $fixed = Settings::emails(config('billing.summary_to'));
        if ($fixed) {
            return $fixed;
        }

        return Staff::where('active', true)->whereNotNull('email')->get()
            ->filter(fn (Staff $s) => Access::allows($s, 'accounts', 'edit'))
            ->pluck('email')->values()->all();
    }

    public static function enabled(): bool
    {
        return Settings::get('invoice_daily_enabled', '1') === '1';
    }

    /** Sends the email if it is switched on and there is anything to invoice. Returns the number of people it went to. */
    public static function send(bool $evenIfOff = false, bool $evenIfEmpty = false): int
    {
        if (! $evenIfOff && ! self::enabled()) {
            return 0;
        }
        $today = InvoiceLine::with('job')->atStage('to_be_invoiced')->whereDate('due_date', today())->orderBy('client_name')->get();
        $earlier = InvoiceLine::atStage('to_be_invoiced')->whereDate('due_date', '<', today())->count();
        $to = self::recipients();
        if ((! $evenIfEmpty && $today->isEmpty() && $earlier === 0) || ! $to) {
            return 0;
        }

        Mail::to($to)->send(new InvoiceSummary($today, $earlier));

        return count($to);
    }
}
