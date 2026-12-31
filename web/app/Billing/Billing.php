<?php

namespace App\Billing;

use App\Models\BillingLine;
use App\Models\RentalJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Billing rules (from the Glide Apps Script AlertInvoice / AmountToInvoice, with its bugs fixed).
 *
 * Advance billing: a line is created on the first day of each rental period, counted from the job's
 * start date. Monthly = same date each month (31 Jan -> 28/29 Feb -> 31 Mar), weekly = every 7 days.
 * A full period is charged at the rate; a last, shorter period is charged rate x days / 30 (monthly)
 * or / 7 (weekly), counting both the first and last day. Daily jobs get one line for the whole rental
 * (rate x days, zul's choice), or one line per day when DAILY_ONE_LINE is false.
 *
 * Lines that came from Glide are never touched: for an imported job, the engine starts after the
 * last period Glide alerted (rental_jobs.last_alert_date), or after the end date Glide knew
 * (rental_jobs.glide_end_date) when the rental was extended in this app. An extension that starts inside a
 * period already invoiced adds an entry for the extra days only (update-134). Engine lines not yet invoiced follow the
 * job when it changes (new dates or rate, cancelled); invoiced ones are left for accounts.
 */
class Billing
{
    public const DAILY_ONE_LINE = true;

    /** First day the app bills jobs that came from Glide, unless config billing.start_date gives another. */
    public const SWITCH_OVER_DAY = '2026-12-17';

    /**
     * The switch-over day. Anything but a real date in the config (no config file on the server, or a blank
     * BILLING_START_DATE) falls back to SWITCH_OVER_DAY: Carbon reads a blank as today, so the first billable
     * day moved on every day and the entries of the days before were removed (28 Dec 2026, update-108).
     */
    public static function switchOverDay(): CarbonImmutable
    {
        $day = trim((string) config('billing.start_date'));

        return CarbonImmutable::parse(preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) ? $day : self::SWITCH_OVER_DAY)->startOfDay();
    }

    /**
     * All billing periods of a job, from the start date to the end date.
     *
     * @return list<array{start: CarbonImmutable, end: CarbonImmutable, amount: float}>
     */
    public static function periods(RentalJob $job, ?CarbonImmutable $from = null, array $fixed = []): array
    {
        $start = CarbonImmutable::parse($job->start_date)->startOfDay();
        $end = CarbonImmutable::parse($job->end_date)->startOfDay();
        $rate = (float) $job->rate;
        $out = [];

        if ($job->rental_type === 'daily' && (self::DAILY_ONE_LINE || $job->batch_daily_billing)) {
            // One line for the whole rental. If part of it was already invoiced and the job was then
            // extended, the extra days become a new line after the invoiced ones.
            $cursor = $from && $from->gt($start) ? $from : $start;
            foreach ($fixed as [$fs, $fe]) {
                if ($fs->gt($cursor) && $fs->lte($end)) {
                    // Days before the invoiced ones that no invoice covers yet.
                    $out[] = ['start' => $cursor, 'end' => $fs->subDay(), 'amount' => round($rate * $cursor->diffInDays($fs), 2)];
                    $cursor = $fs;
                }
                if ($fs->equalTo($cursor) && $fe->gte($cursor)) {
                    $out[] = ['start' => $fs, 'end' => $fe, 'amount' => round($rate * ($fs->diffInDays($fe) + 1), 2)];
                    $cursor = $fe->addDay();
                }
            }
            if ($cursor->lte($end)) {
                $out[] = ['start' => $cursor, 'end' => $end, 'amount' => round($rate * ($cursor->diffInDays($end) + 1), 2)];
            }

            return $out;
        }

        for ($k = 0; ; $k++) {
            [$ps, $next] = match ($job->rental_type) {
                'monthly' => [$start->addMonthsNoOverflow($k), $start->addMonthsNoOverflow($k + 1)],
                'weekly' => [$start->addDays(7 * $k), $start->addDays(7 * ($k + 1))],
                default => [$start->addDays($k), $start->addDays($k + 1)],
            };
            if ($ps->gt($end) || $k > 5000) {
                break;
            }
            $fullEnd = $next->subDay();
            if ($fullEnd->lte($end)) {
                $out[] = ['start' => $ps, 'end' => $fullEnd, 'amount' => round($rate, 2)];
            } else {
                $days = $ps->diffInDays($end) + 1; // both ends counted (the old script was a day short here)
                $per = $job->rental_type === 'monthly' ? 30 : 7;
                $out[] = ['start' => $ps, 'end' => $end, 'amount' => round($rate * $days / $per, 2)];
            }
        }

        if ($from) {
            $out = array_values(array_filter($out, fn ($p) => $p['start']->gte($from)));
        }

        return $out;
    }

    /** Brings one job's engine lines up to date for the given day. Returns how many lines were added. */
    public static function sync(RentalJob $job, ?CarbonImmutable $today = null): int
    {
        $today ??= CarbonImmutable::today();
        // Lines from Glide, credit lines and manually added lines are not the engine's to change.
        $lines = BillingLine::where('job_id', $job->id)->whereNull('glide_row_id')->whereNull('credit_for_id')->where('manual', false)->whereNull('deleted_at')->orderBy('period_start')->get();
        $billable = $job->status === 'confirmed' && ! $job->deleted_at;

        // Imported job: Glide made its lines up to its last alert, and its data is messy (start dates
        // moved after alerting), so the engine only bills periods that start on or after the switch-over
        // day (config billing.start_date) and after Glide's last alert.
        // Days after the end date Glide knew (extended here) were never billed by Glide, whenever they start.
        $from = null;
        $glideEnd = null;
        if ($job->glide_row_id) {
            $from = self::switchOverDay();
            if ($job->last_alert_date && CarbonImmutable::parse($job->last_alert_date)->gte($from)) {
                $from = CarbonImmutable::parse($job->last_alert_date)->addDay();
            }
            $glideEnd = $job->glide_end_date ? CarbonImmutable::parse($job->glide_end_date)->startOfDay() : null;
        }

        // Periods accounts deleted on purpose (e.g. after a machine swap, to keep one invoice) are not made again.
        $removed = BillingLine::where('job_id', $job->id)->whereNull('glide_row_id')->whereNull('credit_for_id')->where('manual', false)->whereNotNull('deleted_at')
            ->where('deleted_by', '!=', 'Billing')->pluck('period_start')->map(fn ($d) => CarbonImmutable::parse($d)->toDateString())->all();

        // An issued invoice deleted by a person still marks where its days end: the entry for the days after it stays its own.
        $gone = BillingLine::where('job_id', $job->id)->whereNull('glide_row_id')->whereNull('credit_for_id')->where('manual', false)->where('invoiced', true)
            ->whereNotNull('deleted_at')->where('deleted_by', '!=', 'Billing')->get();
        $fixed = $lines->where('invoiced', true)->concat($gone)->filter(fn ($l) => $l->period_start && $l->period_end)->sortBy('period_start')->map(fn ($l) => [CarbonImmutable::parse($l->period_start), CarbonImmutable::parse($l->period_end)])->values()->all();
        $periods = $billable ? array_filter(self::entries($job, $from, $glideEnd, $fixed),
            fn ($p) => $p['start']->lte($today) && ! in_array($p['start']->toDateString(), $removed, true)) : [];
        $swapNote = self::swapNote($job);
        $manual = $periods ? BillingLine::where('job_id', $job->id)->where('manual', true)->whereNull('credit_for_id')->whereNull('deleted_at')->get() : collect();

        $added = 0;
        $keep = [];
        DB::transaction(function () use ($job, $lines, $periods, $swapNote, $today, $manual, &$added, &$keep) {
            foreach ($periods as $p) {
                $line = $lines->first(fn ($l) => $l->period_start->equalTo($p['start']));
                $values = [
                    'period_end' => $p['end']->toDateString(), 'rental_type' => $job->rental_type, 'rate' => $job->rate,
                    'amount_to_invoice' => $p['amount'], 'machine_unit_id' => $job->machine?->unit_id, 'client_name' => $job->client?->name,
                ];
                if (! $line) {
                    // Accounts already added this very invoice manually (same days, same amount): no second one.
                    if ($manual->contains(fn ($l) => self::overlaps($l, $p) && $l->period_start->lte($p['start']) && $l->period_end->gte($p['end'])
                        && in_array($p['amount'], [round((float) $l->amount_to_invoice, 2), round((float) $l->invoiced_amount, 2)], true))) {
                        continue;
                    }
                    $check = $p['start']->lt($today) || $manual->contains(fn ($l) => self::overlaps($l, $p)) ? self::lateNote($job, $p['start'], $p['end']) : null;
                    $line = BillingLine::create($values + [
                        'job_id' => $job->id, 'period_start' => $p['start']->toDateString(), 'due_date' => $p['start']->toDateString(),
                        'payment_term_days' => $job->payment_term_days ?? $job->client?->payment_term_days, 'updated_by' => 'Billing',
                    ] + ($swapNote && $swapNote['until'] && $p['start']->lte($swapNote['until'])
                        ? ['flag_note' => $swapNote['note'].' This new line overlaps the invoice already issued for the old machine: delete it to keep that invoice, or issue both.', 'flag_at' => now()]
                        : ($check ? ['flag_note' => $check, 'flag_at' => now()] : [])));
                    $added++;
                } elseif (! $line->invoiced) {
                    $line->fill($values);
                    if ($line->isDirty()) {
                        $line->updated_by = 'Billing';
                        $line->save();
                    }
                }
                $keep[] = $line->id;
            }
            // Not invoiced and no longer part of the job (dates shortened, cancelled, made tentative).
            foreach ($lines as $l) {
                if (! $l->invoiced && ! in_array($l->id, $keep, true)) {
                    $l->update(['deleted_at' => now(), 'deleted_by' => 'Billing']);
                }
            }
        });

        return $added;
    }

    /**
     * The entries the engine should have for a job: its billing periods, less what Glide billed, with a period
     * split where only its first days are invoiced (the rental was extended after that invoice). The rest of
     * such a period is charged what the whole period costs less what the invoiced days cost.
     *
     * @param  list<array{0: CarbonImmutable, 1: CarbonImmutable}>  $fixed  first and last day of each issued invoice
     * @return list<array{start: CarbonImmutable, end: CarbonImmutable, amount: float}>
     */
    private static function entries(RentalJob $job, ?CarbonImmutable $from, ?CarbonImmutable $glideEnd, array $fixed): array
    {
        if ($job->rental_type === 'daily' && (self::DAILY_ONE_LINE || $job->batch_daily_billing)) {
            return self::periods($job, $from && $glideEnd && $glideEnd->lt($from) ? $glideEnd->addDay() : $from, $fixed);
        }
        $per = ['monthly' => 30, 'weekly' => 7][$job->rental_type] ?? 1;
        $out = [];
        foreach (self::periods($job) as $p) {
            $cost = fn (CarbonImmutable $to) => $to->gte($p['end']) ? $p['amount']
                : min($p['amount'], round((float) $job->rate * ($p['start']->diffInDays($to) + 1) / $per, 2));
            $cursor = $p['start'];
            if ($from && $p['start']->lt($from) && ! ($glideEnd && $p['start']->gt($glideEnd))) {
                if (! $glideEnd || $glideEnd->gte($p['end'])) {
                    continue; // billed by Glide
                }
                $cursor = $glideEnd->addDay(); // Glide billed this period up to the end date it knew
            }
            $add = function (CarbonImmutable $to) use (&$out, &$cursor, $p, $cost) {
                $amount = round($cost($to) - ($cursor->gt($p['start']) ? $cost($cursor->subDay()) : 0), 2);
                if ($amount > 0) {
                    $out[] = ['start' => $cursor, 'end' => $to, 'amount' => $amount];
                }
                $cursor = $to->addDay();
            };
            foreach ($fixed as [$fs, $fe]) {
                if ($fs->equalTo($cursor) && $fe->gte($cursor) && $fe->lt($p['end'])) {
                    $add($fe);
                }
            }
            $add($p['end']);
        }

        return $out;
    }

    /** Whether an invoice line with a billing period shares a day with the given period. */
    private static function overlaps(BillingLine $l, array $p): bool
    {
        return $l->period_start && $l->period_end && $l->period_start->lte($p['end']) && $l->period_end->gte($p['start']);
    }

    /**
     * For a replacement job (machine swap): the swap note and the last day already covered by an issued
     * invoice of the broken-down machine. New lines up to that day are flagged for accounts to decide on.
     *
     * @return array{note: string, until: ?CarbonImmutable}|null
     */
    private static function swapNote(RentalJob $job): ?array
    {
        if (! $job->replaced_job_id) {
            return null;
        }
        $flagged = BillingLine::where('job_id', $job->replaced_job_id)->whereNull('deleted_at')->where('invoiced', true)->whereNotNull('flag_note')->get();
        if ($flagged->isEmpty()) {
            return null;
        }

        return ['note' => $flagged->first()->flag_note, 'until' => $flagged->map(fn ($l) => CarbonImmutable::parse($l->period_end ?? $l->due_date))->max()];
    }

    /**
     * For an entry made after its first day (put back, or a job entered late): a note for accounts when the
     * same days may be invoiced already, so nothing is billed twice. Null when there is nothing to check.
     */
    private static function lateNote(RentalJob $job, CarbonImmutable $from, CarbonImmutable $to): ?string
    {
        $others = BillingLine::where('job_id', $job->id)->whereNull('glide_row_id')->whereNull('credit_for_id')->where('due_date', '>=', $from->toDateString())->get();
        $byHand = $others->first(fn ($l) => $l->manual && ! $l->deleted_at)
            ?? BillingLine::where('job_id', $job->id)->where('manual', true)->whereNull('deleted_at')
                ->where('period_start', '<=', $to->toDateString())->where('period_end', '>=', $from->toDateString())->first();
        $issued = $job->rental_type === 'daily' ? $others->first(fn ($l) => ! $l->manual && $l->invoiced && ! $l->deleted_at) : null;
        $deleted = $others->first(fn ($l) => ! $l->manual && $l->deleted_at && $l->deleted_by !== 'Billing' && $l->period_start?->lte($to));
        $why = match (true) {
            (bool) $byHand => 'an invoice was also manually added for this job'.($byHand->invoice_no ? ' ('.$byHand->invoice_no.')' : ''),
            (bool) $issued => 'other days of this job are already invoiced'.($issued->invoice_no ? ' ('.$issued->invoice_no.')' : ''),
            (bool) $deleted => $deleted->deleted_by.' deleted an entry for part of these days',
            default => null,
        };

        return $why ? ($from->lt(today()) ? 'This entry was added late, and ' : 'For this entry, ').$why.'. Check that '.$from->format('j M').' – '.$to->format('j M Y').' is not invoiced already: delete this entry if it is.' : null;
    }

    /** What the rules charge for one stretch of days of a job (the sum of its periods). */
    public static function amountFor(RentalJob $job, CarbonImmutable $from, CarbonImmutable $to): float
    {
        if ($to->lt($from)) {
            return 0.0;
        }
        $part = new RentalJob(['rental_type' => $job->rental_type, 'rate' => $job->rate, 'start_date' => $from->toDateString(), 'end_date' => $to->toDateString()]);

        return round(array_sum(array_column(self::periods($part), 'amount')), 2);
    }

    /**
     * Early end date: for each invoice already issued that covers days after the new end date, works out
     * the refund for the days not used, flags the invoice, and adds a credit-note line (negative amount)
     * linked to it, both shown to accounts as "to check".
     *
     * @return list<BillingLine> the credit-note lines made
     */
    public static function creditEarlyEnd(RentalJob $job, CarbonImmutable $oldEnd, CarbonImmutable $newEnd, string $by): array
    {
        $note = 'This is an autogenerated remarks : The end date was changed from '.$oldEnd->format('F j, Y').' to '.$newEnd->format('F j, Y').'.';
        $made = [];
        $issued = BillingLine::where('job_id', $job->id)->whereNull('deleted_at')->whereNull('credit_for_id')->where('invoiced', true)->get();
        foreach ($issued as $line) {
            // App lines carry their billing period. Glide lines carry the job dates instead, so their period
            // is taken from the due date (Glide alerted at the start of each period).
            if ($line->glide_row_id) {
                $ps = CarbonImmutable::parse($line->due_date);
                $pe = match ($job->rental_type) {
                    'monthly' => $ps->addMonthsNoOverflow(1)->subDay(),
                    'weekly' => $ps->addDays(6),
                    default => CarbonImmutable::parse($line->period_end ?? $line->due_date),
                };
            } else {
                $ps = CarbonImmutable::parse($line->period_start);
                $pe = CarbonImmutable::parse($line->period_end);
            }
            // An entry for the extra days of an extension starts inside a period: count from that period's first day.
            $anchor = $ps;
            if (! $line->glide_row_id && ! $line->manual && $job->rental_type !== 'daily') {
                $whole = (clone $job)->forceFill(['end_date' => $oldEnd->toDateString()]);
                $anchor = collect(self::periods($whole))->last(fn ($p) => $p['start']->lte($ps))['start'] ?? $ps;
            }
            $before = $anchor->lt($ps) ? self::amountFor($job, $anchor, $ps->subDay()) : 0.0;
            $pe = $pe->min($oldEnd);
            if ($pe->lte($newEnd)) {
                continue;
            }
            $full = self::amountFor($job, $anchor, $pe) - $before;
            $kept = $ps->gt($newEnd) ? 0.0 : self::amountFor($job, $anchor, $newEnd) - $before;
            $paid = (float) ($line->invoiced_amount ?? $line->amount_to_invoice);
            $refund = round(min($paid, max(0, $full - $kept)), 2);
            if ($refund <= 0) {
                continue;
            }
            $from = $ps->max($newEnd->addDay());
            $line->update(['flag_note' => $note.' A credit note of RM '.number_format($refund, 2).' is to be issued for '.$from->format('j M').' – '.$pe->format('j M Y').'.', 'flag_at' => now(), 'flag_ack_at' => null, 'flag_ack_by' => null]);
            $made[] = BillingLine::create([
                'job_id' => $job->id, 'machine_unit_id' => $line->machine_unit_id ?? $job->machine?->unit_id, 'client_name' => $line->client_name ?? $job->client?->name,
                'period_start' => $from->toDateString(), 'period_end' => $pe->toDateString(), 'due_date' => today()->toDateString(),
                'rental_type' => $job->rental_type, 'rate' => $job->rate, 'amount_to_invoice' => -$refund,
                'remarks' => $note, 'credit_for_id' => $line->id, 'updated_by' => $by,
                'flag_note' => $note.' Credit note for invoice '.($line->invoice_no ?: '#'.$line->id).': RM '.number_format($refund, 2).' for '.$from->format('j M').' – '.$pe->format('j M Y').' not used.',
                'flag_at' => now(),
            ]);
        }

        return $made;
    }

    private static bool $dailyRun = false;

    /** Whether the entries being made are those of syncAll (the next periods of running rentals). */
    public static function inDailyRun(): bool
    {
        return self::$dailyRun;
    }

    /** Runs the engine for every job that can still have lines to make or change. */
    public static function syncAll(?CarbonImmutable $today = null): int
    {
        $today ??= CarbonImmutable::today();
        $added = 0;
        self::$dailyRun = true;
        try {
            RentalJob::with(['machine', 'client'])
                ->where('start_date', '<=', $today->toDateString())
                ->where(function ($q) use ($today) {
                    $q->where(fn ($q) => $q->where('status', 'confirmed')->whereNull('deleted_at')->where('end_date', '>=', $today->subDays(62)->toDateString()))
                        ->orWhereIn('id', BillingLine::select('job_id')->whereNull('glide_row_id')->whereNull('deleted_at')->where('invoiced', false));
                })
                ->orderBy('id')->each(function (RentalJob $job) use ($today, &$added) {
                    $added += self::sync($job, $today);
                });
        } finally {
            self::$dailyRun = false;
        }

        return $added;
    }

    /** Cache key of the day's run. "3": the first page opened after update-134 runs it again and adds the entries of rentals already extended. */
    public static function dayKey(): string
    {
        return 'billing-sync-3:'.today()->toDateString();
    }

    /** Runs syncAll at most once a day, for screens opened before the morning cron has run. */
    public static function syncAllOncePerDay(): void
    {
        Cache::remember(self::dayKey(), now()->endOfDay(), function () {
            self::syncAll();

            return true;
        });
        DailySummary::opened();
    }
}
