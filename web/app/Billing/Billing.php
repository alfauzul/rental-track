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
 * last period Glide alerted (rental_jobs.last_alert_date). Engine lines not yet invoiced follow the
 * job when it changes (new dates or rate, cancelled); invoiced ones are left for accounts.
 */
class Billing
{
    public const DAILY_ONE_LINE = true;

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
        $lines = BillingLine::where('job_id', $job->id)->whereNull('glide_row_id')->whereNull('deleted_at')->orderBy('period_start')->get();
        $billable = $job->status === 'confirmed' && ! $job->deleted_at;

        // Imported job: Glide made its lines up to its last alert, and its data is messy (start dates
        // moved after alerting), so the engine only bills periods that start on or after the switch-over
        // day (config billing.start_date) and after Glide's last alert.
        $from = null;
        if ($job->glide_row_id) {
            $from = CarbonImmutable::parse(config('billing.start_date'))->startOfDay();
            if ($job->last_alert_date && CarbonImmutable::parse($job->last_alert_date)->gte($from)) {
                $from = CarbonImmutable::parse($job->last_alert_date)->addDay();
            }
            if ($job->rental_type !== 'daily' || ! self::DAILY_ONE_LINE) {
                $from = collect(self::periods($job))->first(fn ($p) => $p['start']->gte($from))['start']
                    ?? CarbonImmutable::parse($job->end_date)->addDay();
            }
        }

        // Periods accounts deleted on purpose (e.g. after a machine swap, to keep one invoice) are not made again.
        $removed = BillingLine::where('job_id', $job->id)->whereNull('glide_row_id')->whereNotNull('deleted_at')
            ->where('deleted_by', '!=', 'Billing')->pluck('period_start')->map(fn ($d) => CarbonImmutable::parse($d)->toDateString())->all();

        $fixed = $lines->where('invoiced', true)->map(fn ($l) => [CarbonImmutable::parse($l->period_start), CarbonImmutable::parse($l->period_end)])->values()->all();
        $periods = $billable ? array_filter(self::periods($job, $from, $fixed),
            fn ($p) => $p['start']->lte($today) && ! in_array($p['start']->toDateString(), $removed, true)) : [];
        $swapNote = self::swapNote($job);

        $added = 0;
        $keep = [];
        DB::transaction(function () use ($job, $lines, $periods, $swapNote, &$added, &$keep) {
            foreach ($periods as $p) {
                $line = $lines->first(fn ($l) => $l->period_start->equalTo($p['start']));
                $values = [
                    'period_end' => $p['end']->toDateString(), 'rental_type' => $job->rental_type, 'rate' => $job->rate,
                    'amount_to_invoice' => $p['amount'], 'machine_unit_id' => $job->machine?->unit_id, 'client_name' => $job->client?->name,
                ];
                if (! $line) {
                    $line = BillingLine::create($values + [
                        'job_id' => $job->id, 'period_start' => $p['start']->toDateString(), 'due_date' => $p['start']->toDateString(),
                        'payment_term_days' => $job->payment_term_days ?? $job->client?->payment_term_days, 'updated_by' => 'Billing',
                    ] + ($swapNote && $swapNote['until'] && $p['start']->lte($swapNote['until'])
                        ? ['flag_note' => $swapNote['note'].' This new line overlaps the invoice already issued for the old machine: delete it to keep that invoice, or issue both.', 'flag_at' => now()]
                        : []));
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

    /** Runs the engine for every job that can still have lines to make or change. */
    public static function syncAll(?CarbonImmutable $today = null): int
    {
        $today ??= CarbonImmutable::today();
        $added = 0;
        RentalJob::with(['machine', 'client'])
            ->where('start_date', '<=', $today->toDateString())
            ->where(function ($q) use ($today) {
                $q->where(fn ($q) => $q->where('status', 'confirmed')->whereNull('deleted_at')->where('end_date', '>=', $today->subDays(62)->toDateString()))
                    ->orWhereIn('id', BillingLine::select('job_id')->whereNull('glide_row_id')->whereNull('deleted_at')->where('invoiced', false));
            })
            ->orderBy('id')->each(function (RentalJob $job) use ($today, &$added) {
                $added += self::sync($job, $today);
            });

        return $added;
    }

    /** Runs syncAll at most once a day, for screens opened before the morning cron has run. */
    public static function syncAllOncePerDay(): void
    {
        Cache::remember('billing-sync:'.today()->toDateString(), now()->endOfDay(), function () {
            self::syncAll();

            return true;
        });
    }
}
