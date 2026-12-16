<?php

namespace App\Billing;

use App\Mail\InvoiceSummary;
use App\Models\InvoiceLine;
use App\Models\Staff;
use App\Support\Access;
use Illuminate\Support\Facades\Mail;

/** The 8 AM "Invoice Summary for Today" email to accounts (replaces the Glide Apps Script email). */
class DailySummary
{
    /** @return list<string> */
    public static function recipients(): array
    {
        $fixed = array_filter(array_map('trim', explode(',', (string) config('billing.summary_to'))));
        if ($fixed) {
            return array_values($fixed);
        }

        return Staff::where('active', true)->whereNotNull('email')->get()
            ->filter(fn (Staff $s) => Access::allows($s, 'accounts', 'edit'))
            ->pluck('email')->values()->all();
    }

    /** Sends the email if there is anything to invoice. Returns the number of people it went to. */
    public static function send(): int
    {
        $today = InvoiceLine::with('job')->atStage('to_be_invoiced')->whereDate('due_date', today())->orderBy('client_name')->get();
        $earlier = InvoiceLine::atStage('to_be_invoiced')->whereDate('due_date', '<', today())->count();
        $to = self::recipients();
        if (($today->isEmpty() && $earlier === 0) || ! $to) {
            return 0;
        }

        Mail::to($to)->send(new InvoiceSummary($today, $earlier));

        return count($to);
    }
}
