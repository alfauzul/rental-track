<?php

namespace App\Billing;

use App\Mail\InvoiceSummary;
use App\Models\InvoiceLine;
use App\Support\EmailNotices;
use Illuminate\Support\Facades\Mail;

/** The 8 AM "Invoice Summary for Today" email to accounts (replaces the Glide Apps Script email). */
class DailySummary
{
    /**
     * Who gets it: set by an admin under Settings > Email notifications (see EmailNotices).
     *
     * @return list<string>
     */
    public static function recipients(): array
    {
        return EmailNotices::recipients('invoice_daily');
    }

    public static function enabled(): bool
    {
        return EmailNotices::enabled('invoice_daily');
    }

    /**
     * Sends the email if it is switched on and there is anything to invoice. Returns the number of people it went to.
     * With $testTo it goes to that address only, whatever the settings say.
     */
    public static function send(?string $testTo = null): int
    {
        if (! $testTo && ! self::enabled()) {
            return 0;
        }
        $today = InvoiceLine::with('job')->atStage('to_be_invoiced')->whereDate('due_date', today())->orderBy('client_name')->get();
        $earlier = InvoiceLine::atStage('to_be_invoiced')->whereDate('due_date', '<', today())->count();
        $to = $testTo ? [$testTo] : self::recipients();
        if ((! $testTo && $today->isEmpty() && $earlier === 0) || ! $to) {
            return 0;
        }

        Mail::to($to)->send(new InvoiceSummary($today, $earlier));

        return count($to);
    }
}
