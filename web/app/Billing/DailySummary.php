<?php

namespace App\Billing;

use App\Mail\InvoiceSummary;
use App\Models\InvoiceLine;
use App\Support\EmailNotices;
use App\Support\Settings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * The "To invoice" email to accounts: the Non-MMHE entries due today and the late ones, listed as on Invoices > To invoice,
 * and how many MMHE invoices are to be issued. Sent two ways (zul 31 Dec 2026, update-162):
 * - every morning at 8 by billing:daily, which covers the next periods of running rentals; when that task did not run,
 *   by the first person with Accounts access who opens Home or Invoices from 8:15;
 * - at once when a Non-MMHE entry is added by a new job, an extension or by hand (see BillingLine::booted).
 */
class DailySummary
{
    /** app_settings name: the day the morning list was last sent. */
    private const SENT_ON = 'invoice_daily_sent_on';

    /** Entries added on this page. @var list<int> */
    private static array $added = [];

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
    public static function entryAdded(int $id): void
    {
        self::$added[] = $id;
        self::hook();
    }

    /** Someone opened Home or Invoices: send the morning list if the 8 AM task did not. */
    public static function opened(): void
    {
        if (now()->format('H:i') >= '08:15' && self::morningDue()) {
            self::hook();
        }
    }

    private static function hook(): void
    {
        if (self::$hookedApp === spl_object_id(app())) {
            return;
        }
        self::$hookedApp = spl_object_id(app());
        app()->terminating(function () {
            self::$hookedApp = null;
            try {
                // After a failed try the next one waits 10 minutes, so not every page tries.
                if (now()->format('H:i') >= '08:15' && self::morningDue() && Cache::add('to-invoice-morning-try', true, 600)) {
                    self::sendMorning();
                }
                self::sendAdded();
            } catch (\Throwable $e) {
                Log::error('To invoice email failed: '.$e->getMessage());
            }
        });
    }

    private static function morningDue(): bool
    {
        return self::enabled() && Settings::get(self::SENT_ON) !== today()->toDateString() && self::recipients();
    }

    /** The morning list, once a day, unless there is nothing to invoice. Returns the number of people it went to. */
    public static function sendMorning(): int
    {
        // One at a time, so the task and a person opening the app do not both send it.
        return Cache::lock('to-invoice-email', 60)->block(10, function () {
            Settings::flush();
            if (! self::morningDue()) {
                return 0;
            }
            Billing::syncAllOncePerDay();
            $to = self::recipients();
            $mail = self::mail();
            $any = $mail->today->isNotEmpty() || $mail->late->isNotEmpty() || $mail->mmhe > 0;
            if ($any) {
                Mail::to($to)->send($mail);
            }
            Settings::set(self::SENT_ON, today()->toDateString(), 'Billing');
            self::$added = []; // they were on that list

            return $any ? count($to) : 0;
        });
    }

    /** The list again with the entries just added marked New; nothing when they are MMHE, issued already or not due yet. */
    private static function sendAdded(): void
    {
        [$ids, self::$added] = [self::$added, []];
        if (! $ids || ! self::enabled() || ! ($to = self::recipients())) {
            return;
        }
        Billing::syncAllOncePerDay();
        $mail = self::mail($ids);
        if ($mail->new->isNotEmpty()) {
            Mail::to($to)->send($mail);
        }
    }

    /** Settings > Email notifications > Send a test to me: the list as it is now. */
    public static function send(string $to): void
    {
        Billing::syncAllOncePerDay(); // The day's entries must exist first, as on the Invoices page.
        Mail::to($to)->send(self::mail());
    }

    /** @param  list<int>  $added */
    private static function mail(array $added = []): InvoiceSummary
    {
        $due = InvoiceLine::atStage('to_be_invoiced')->whereDate('due_date', '<=', today());
        $lines = (clone $due)->mmhe(false)->orderBy('due_date')->orderBy('id')->get();
        [$today, $late] = $lines->partition(fn (InvoiceLine $l) => $l->due_date->isToday());

        return new InvoiceSummary($today, $late, (clone $due)->mmhe(true)->count(), $lines->whereIn('id', $added));
    }
}
