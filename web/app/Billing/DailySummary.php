<?php

namespace App\Billing;

use App\Mail\InvoiceSummary;
use App\Models\InvoiceLine;
use App\Support\EmailNotices;
use Illuminate\Support\Facades\Mail;

/**
 * The 8 AM "To invoice" email to accounts (update-160): the Non-MMHE entries due today and the late ones, listed as on
 * Invoices > To invoice, and how many MMHE invoices are to be issued.
 */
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
        $to = $testTo ? [$testTo] : self::recipients();
        if (! $to) {
            return 0;
        }
        // The day's entries must exist first, as on the Invoices page: a test can be the first thing opened that day.
        Billing::syncAllOncePerDay();
        $due = InvoiceLine::atStage('to_be_invoiced')->whereDate('due_date', '<=', today());
        $lines = (clone $due)->mmhe(false)->orderBy('due_date')->orderBy('id')->get();
        $mmhe = (clone $due)->mmhe(true)->count();
        if (! $testTo && $lines->isEmpty() && $mmhe === 0) {
            return 0;
        }
        [$today, $late] = $lines->partition(fn (InvoiceLine $l) => $l->due_date->isToday());

        Mail::to($to)->send(new InvoiceSummary($today, $late, $mmhe));

        return count($to);
    }
}
