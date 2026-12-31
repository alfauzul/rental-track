<?php

namespace App\Billing;

use App\Mail\InvoiceSummary;
use App\Models\InvoiceLine;
use App\Support\EmailNotices;
use App\Support\Settings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * The "To invoice" email to accounts: the Non-MMHE entries due today and the late ones, listed as on Invoices > To invoice,
 * and how many MMHE invoices are to be issued. Sent as soon as new Non-MMHE entries appear there (zul 31 Dec 2026, update-161),
 * once per entry: a new BillingLine asks for the check (see BillingLine::booted), and billing:daily checks too.
 */
class DailySummary
{
    /** app_settings name: ids of the entries already emailed. */
    private const EMAILED = 'invoice_daily_emailed';

    private static bool $pending = false;

    private static ?int $hookedApp = null;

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

    /** An entry was added: once the page has been sent to the browser, email it. All entries of one page go in one email. */
    public static function entryAdded(): void
    {
        self::$pending = true;
        if (self::$hookedApp === spl_object_id(app())) {
            return;
        }
        self::$hookedApp = spl_object_id(app());
        app()->terminating(function () {
            self::$hookedApp = null;
            if (! self::$pending) {
                return;
            }
            try {
                self::sendNew();
            } catch (\Throwable $e) { // Not marked as emailed, so the next check tries again.
                Log::error('To invoice email failed: '.$e->getMessage());
            }
        });
    }

    /** Forget the entries just added (billing:daily --no-email). The next check still finds them. */
    public static function skip(): void
    {
        self::$pending = false;
    }

    /** Emails the list if there are entries on it that were not emailed before. Returns the number of people it went to. */
    public static function sendNew(): int
    {
        self::$pending = false;
        if (! self::enabled() || ! ($to = self::recipients())) {
            return 0;
        }

        // One at a time, so two people opening the app together do not send the same entries twice.
        return Cache::lock('to-invoice-email', 60)->block(10, function () use ($to) {
            Billing::syncAllOncePerDay();
            self::$pending = false;
            Settings::flush();
            $emailed = json_decode((string) Settings::get(self::EMAILED), true) ?: [];
            $lines = self::due()->mmhe(false)->orderBy('due_date')->orderBy('id')->get();
            $new = $lines->whereNotIn('id', $emailed);
            if ($new->isEmpty()) {
                return 0;
            }
            Mail::to($to)->send(self::mail($lines, $new));
            // Entries still open, and the latest others: one that is deleted and restored, or set back to not invoiced, is not new.
            $keep = $lines->pluck('id')->concat(collect($emailed)->sortDesc()->take(500))->unique()->values()->all();
            Settings::set(self::EMAILED, json_encode($keep), 'Billing');

            return count($to);
        });
    }

    /** Settings > Email notifications > Send a test to me: the list as it is now. */
    public static function send(string $to): void
    {
        Billing::syncAllOncePerDay(); // The day's entries must exist first, as on the Invoices page.
        Mail::to($to)->send(self::mail(self::due()->mmhe(false)->orderBy('due_date')->orderBy('id')->get()));
    }

    private static function due(): Builder
    {
        return InvoiceLine::atStage('to_be_invoiced')->whereDate('due_date', '<=', today());
    }

    private static function mail(Collection $lines, ?Collection $new = null): InvoiceSummary
    {
        [$today, $late] = $lines->partition(fn (InvoiceLine $l) => $l->due_date->isToday());

        return new InvoiceSummary($today, $late, self::due()->mmhe(true)->count(), $new ?? collect());
    }
}
