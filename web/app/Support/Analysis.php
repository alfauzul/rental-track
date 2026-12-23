<?php

namespace App\Support;

use App\Billing\Billing;
use App\Models\RentalJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Utilization and income for a date range (update-51, zul 19 Dec).
 *
 * Counted machines: own fleet, Active and "count in own fleet totals" (the Home fleet cards use the same set).
 * - Time utilization = days on a confirmed job / days available. A machine is available from the start of the
 *   range, or from its own date (or its first job, if earlier) when it joined later.
 * - Potential income = every counted machine rented every available day at the End User monthly rate
 *   (Rental Rate page): a full calendar month earns the monthly rate, part of a month earns rate x days / days in month.
 * - Firmed income = confirmed jobs, priced by the billing rules; each billing period's amount is spread evenly
 *   over its days and only the days inside the range count.
 *   Transport charges are added once, when the job starts in the range.
 * - Invoiced income = issued invoices dated in the range, net of credit notes (matches the Glide figure).
 */
class Analysis
{
    public const MAX_DAYS = 3660;

    /** End User (own_fleet row) and Cross Rental Partners (cross_rent row) monthly rate per model. */
    public static function rates(): array
    {
        $out = [];
        foreach (DB::table('rate_card')->get() as $r) {
            $key = self::modelKey($r->model);
            $who = $r->ownership === 'cross_rent' ? 'partner' : 'end_user';
            $out[$key][$who] = (float) $r->monthly_rate;
            $out[$key][$who.'_by_type'] = ['monthly' => (float) $r->monthly_rate, 'weekly' => (float) $r->weekly_rate, 'daily' => (float) $r->daily_rate];
        }

        return $out;
    }

    /** For the job form: model key => [model, end_user => [monthly, weekly, daily], partner => [...]]. */
    public static function rateCard(): array
    {
        $out = [];
        foreach (DB::table('rate_card')->orderBy('id')->get() as $r) {
            $key = self::modelKey($r->model);
            $out[$key]['model'] ??= $r->model;
            $out[$key][$r->ownership === 'cross_rent' ? 'partner' : 'end_user'] = [
                'monthly' => $r->monthly_rate !== null ? (float) $r->monthly_rate : null,
                'weekly' => $r->weekly_rate !== null ? (float) $r->weekly_rate : null,
                'daily' => $r->daily_rate !== null ? (float) $r->daily_rate : null,
            ];
        }

        return $out;
    }

    /** Matches "JLG-E450AJ" to "E450AJ", "Z-45/25J dc" to "Z-45/25J DC". */
    public static function modelKey(?string $model): string
    {
        $k = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $model));

        return str_starts_with($k, 'JLG') && strlen($k) > 5 && ! ctype_digit(substr($k, 3, 1)) ? substr($k, 3) : $k;
    }

    /** Own fleet machines counted in utilization. */
    public static function counted(): Collection
    {
        return DB::table('machines')->where('ownership', 'own_fleet')->where('hidden', false)->where('in_fleet', true)
            ->orderBy('unit_id')->get(['id', 'unit_id', 'model', 'category', 'machine_type', 'own_date']);
    }

    /** Machines left out: own fleet inactive or not counted. */
    public static function excluded(): Collection
    {
        return DB::table('machines')->where('ownership', 'own_fleet')->where(fn ($q) => $q->where('hidden', true)->orWhere('in_fleet', false))
            ->orderBy('unit_id')->pluck('unit_id');
    }

    /** Time utilization only (for the Today / 3 / 6 months cards). */
    public static function utilization(CarbonImmutable $from, CarbonImmutable $to): ?float
    {
        $r = self::machines($from, $to, false);
        $avail = array_sum(array_column($r, 'available'));

        return $avail ? array_sum(array_column($r, 'rented')) / $avail : null;
    }

    /**
     * Per-machine figures for the counted machines, with a month-by-month breakdown.
     * Days are worked out as whole-day numbers (not date objects) so a year or more stays quick.
     *
     * @return array<int, array{id:int, unit:string, model:?string, category:?string, type:string, available:int, rented:int, firmed:float, potential:float, rate:?float, months:array}>
     */
    public static function machines(CarbonImmutable $from, CarbonImmutable $to, bool $money = true): array
    {
        $machines = self::counted();
        $ids = $machines->pluck('id')->all();
        $jobs = RentalJob::live()->where('status', 'confirmed')->whereIn('machine_id', $ids)
            ->where('start_date', '<=', $to->toDateString())->where('end_date', '>=', $from->toDateString())
            ->get(['id', 'machine_id', 'start_date', 'end_date', 'rental_type', 'rate'])
            ->groupBy('machine_id');
        $firstJob = RentalJob::live()->where('status', 'confirmed')->whereIn('machine_id', $ids)
            ->groupBy('machine_id')->selectRaw('machine_id, MIN(start_date) AS first')->pluck('first', 'machine_id');
        $rates = $money ? self::rates() : [];
        $fromN = self::dayN($from);
        $toN = self::dayN($to);
        $months = self::months($from, $to);
        $monthOf = [];
        foreach ($months as $mk => [$ms, $me]) {
            for ($d = $ms; $d <= $me; $d++) {
                $monthOf[$d] = $mk;
            }
        }

        $out = [];
        foreach ($machines as $m) {
            $startN = $fromN;
            if ($m->own_date) {
                $joined = min(self::dayN($m->own_date), isset($firstJob[$m->id]) ? self::dayN($firstJob[$m->id]) : PHP_INT_MAX);
                $startN = max($fromN, $joined);
            }
            $rate = $rates[self::modelKey($m->model)]['end_user'] ?? null;
            $per = [];
            foreach ($months as $mk => [$ms, $me, $dim]) {
                $avail = max(0, min($me, $toN) - max($ms, $startN) + 1);
                $per[$mk] = ['available' => $avail, 'rented' => 0, 'firmed' => 0.0, 'potential' => $rate ? $rate * $avail / $dim : 0.0];
            }

            // Days on hire, overlapping jobs (e.g. a swap) counted once.
            $days = [];
            foreach ($jobs[$m->id] ?? [] as $j) {
                $je = min(self::dayN($j->end_date), $toN);
                for ($d = max(self::dayN($j->start_date), $startN); $d <= $je; $d++) {
                    $days[$d] = true;
                }
                if ($money) {
                    foreach (self::jobByMonth($j, $months) as $mk => $v) {
                        $per[$mk]['firmed'] += $v;
                    }
                }
            }
            foreach ($days as $d => $_) {
                $per[$monthOf[$d]]['rented']++;
            }

            $out[] = [
                'id' => $m->id, 'unit' => $m->unit_id, 'model' => $m->model, 'category' => $m->category, 'type' => $m->machine_type, 'rate' => $rate ?: null,
                'available' => array_sum(array_column($per, 'available')), 'rented' => count($days),
                'firmed' => round(array_sum(array_column($per, 'firmed')), 2),
                'potential' => round(array_sum(array_column($per, 'potential')), 2),
                'months' => $per,
            ];
        }

        return $out;
    }

    /** Whole-day number of a date (days since 1970-01-01). */
    public static function dayN($date): int
    {
        return intdiv(strtotime(($date instanceof \DateTimeInterface ? $date->format('Y-m-d') : substr((string) $date, 0, 10)).' 00:00:00 UTC'), 86400);
    }

    /** "Y-m" => [first day number in range, last day number in range, days in the calendar month]. */
    public static function months(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $out = [];
        for ($m = $from->startOfMonth(); $m->lte($to); $m = $m->addMonthNoOverflow()) {
            $out[$m->format('Y-m')] = [max(self::dayN($m), self::dayN($from)), min(self::dayN($m->endOfMonth()), self::dayN($to)), $m->daysInMonth];
        }

        return $out;
    }

    /** A job's billed amount by month, for the days inside the months given (each period spread evenly by day). */
    public static function jobByMonth(RentalJob $job, array $months): array
    {
        $out = [];
        foreach (Billing::periods($job) as $p) {
            $ps = self::dayN($p['start']);
            $pe = self::dayN($p['end']);
            $len = $pe - $ps + 1;
            foreach ($months as $mk => [$ms, $me]) {
                $o = min($pe, $me) - max($ps, $ms) + 1;
                if ($o > 0) {
                    $out[$mk] = ($out[$mk] ?? 0) + $p['amount'] * $o / $len;
                }
            }
        }

        return $out;
    }

    /** Everything the Analysis page shows for one range. */
    public static function build(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = self::machines($from, $to);
        $owner = DB::table('machines')->pluck('ownership', 'id');
        $ownerByUnit = DB::table('machines')->pluck('ownership', 'unit_id');
        $modelById = DB::table('machines')->pluck('model', 'id');
        $endUser = self::rates();

        // Firmed (confirmed) and tentative jobs, all machines.
        $jobs = RentalJob::live()->whereIn('status', ['confirmed', 'tentative'])
            ->where('start_date', '<=', $to->toDateString())->where('end_date', '>=', $from->toDateString())
            ->with('client:id,name')->get();
        $firmed = ['own_fleet' => 0.0, 'cross_rent' => 0.0];
        $transport = ['own_fleet' => 0.0, 'cross_rent' => 0.0];
        $tentative = 0.0;
        $ownFirmedForList = 0.0;
        $clients = [];
        $monthB = self::months($from, $to);
        $months = array_keys($monthB);
        $trend = array_fill_keys($months, ['firmed' => 0.0, 'invoiced' => 0.0, 'potential' => 0.0, 'counted' => 0.0, 'rented' => 0, 'available' => 0]);
        $listValue = 0.0; // the same days at End User rates, for rate realisation
        foreach ($jobs as $j) {
            $own = ($owner[$j->machine_id] ?? 'own_fleet') === 'cross_rent' ? 'cross_rent' : 'own_fleet';
            if ($j->status === 'tentative') {
                $tentative += array_sum(self::jobByMonth($j, $monthB));

                continue;
            }
            $jobSum = 0.0;
            foreach (self::jobByMonth($j, $monthB) as $mk => $v) {
                $jobSum += $v;
                $firmed[$own] += $v;
                $trend[$mk]['firmed'] += $v;
                $name = $j->client->name ?? 'Unknown client';
                $clients[$name] = ($clients[$name] ?? 0) + $v;
            }
            // Transport charge: counted once, in the month the job starts.
            if ((float) $j->transport_charge && CarbonImmutable::parse($j->start_date)->betweenIncluded($from, $to)) {
                $tc = (float) $j->transport_charge;
                $transport[$own] += $tc;
                $trend[CarbonImmutable::parse($j->start_date)->format('Y-m')]['firmed'] += $tc;
                $name = $j->client->name ?? 'Unknown client';
                $clients[$name] = ($clients[$name] ?? 0) + $tc;
            }
            // Rate achieved: the same job priced at the End User rate for its rental type.
            $list = $endUser[self::modelKey($modelById[$j->machine_id] ?? null)]['end_user_by_type'][$j->rental_type] ?? 0;
            if ($own === 'own_fleet' && $list > 0) {
                $listJob = new RentalJob(['rental_type' => $j->rental_type, 'rate' => $list, 'start_date' => $j->start_date, 'end_date' => $j->end_date]);
                $listValue += array_sum(self::jobByMonth($listJob, $monthB));
                $ownFirmedForList += $jobSum;
            }
        }

        // Invoiced: issued invoices dated in the range, net of credit notes (as Glide counted them).
        $invoiced = ['own_fleet' => 0.0, 'cross_rent' => 0.0];
        $lines = DB::table('invoice_lines as l')->leftJoin('rental_jobs as j', 'j.id', '=', 'l.job_id')
            ->whereNull('l.deleted_at')->where('l.invoiced', true)->whereNull('l.credit_for_id')
            ->whereBetween('l.invoice_date', [$from->toDateString(), $to->toDateString()])
            ->get(['l.invoice_date', 'l.invoiced_amount', 'l.cn_amount', 'l.machine_unit_id', 'j.machine_id']);
        foreach ($lines as $l) {
            $net = (float) $l->invoiced_amount - (float) $l->cn_amount;
            $own = (($l->machine_id ? ($owner[$l->machine_id] ?? null) : null) ?? ($ownerByUnit[$l->machine_unit_id] ?? 'own_fleet')) === 'cross_rent' ? 'cross_rent' : 'own_fleet';
            $invoiced[$own] += $net;
            $trend[substr($l->invoice_date, 0, 7)]['invoiced'] += $net;
        }

        // Monthly utilization and potential (counted machines).
        foreach ($rows as $r) {
            foreach ($r['months'] as $mk => $v) {
                $trend[$mk]['rented'] += $v['rented'];
                $trend[$mk]['available'] += $v['available'];
                $trend[$mk]['potential'] += $v['potential'];
                $trend[$mk]['counted'] += $v['firmed'];
            }
        }

        $range = [$from->toDateString(), $to->toDateString()];
        $collected = (float) DB::table('payments')->whereNull('deleted_at')->whereBetween('payment_date', $range)->sum('amount');
        $creditNotes = (float) DB::table('invoice_lines')->whereNull('deleted_at')->whereNull('credit_for_id')->where('cn_issued', true)
            ->whereBetween('cn_date', $range)->sum('cn_amount');
        $recv = DB::table('invoice_status')->where('invoiced', true)->whereNull('credit_for_id')->where('payment_received', false)
            ->selectRaw('SUM(GREATEST(net_amount - paid_amount, 0)) AS open_amt, SUM(CASE WHEN payment_due_date < CURRENT_DATE THEN GREATEST(net_amount - paid_amount, 0) ELSE 0 END) AS overdue_amt, COUNT(*) AS n')
            ->first();

        $available = array_sum(array_column($rows, 'available'));
        $rented = array_sum(array_column($rows, 'rented'));
        $potential = array_sum(array_column($rows, 'potential'));
        $countedFirmed = array_sum(array_column($rows, 'firmed'));
        $days = $from->diffInDays($to) + 1;
        arsort($clients);

        return [
            'rows' => $rows,
            'models' => self::groupBy($rows, 'model', 'No model'),
            'categories' => self::groupBy($rows, 'category', 'No category'),
            'utilization' => $available ? $rented / $available : null,
            'available' => $available, 'rented' => $rented, 'days' => $days,
            'avg_on_rent' => $days ? $rented / $days : 0, 'units' => count($rows),
            'idle' => count(array_filter($rows, fn ($r) => $r['available'] && ! $r['rented'])),
            'potential' => $potential,
            'firmed' => ['own_fleet' => $firmed['own_fleet'] + $transport['own_fleet'], 'cross_rent' => $firmed['cross_rent'] + $transport['cross_rent']],
            'rental' => array_sum($firmed), 'transport' => array_sum($transport),
            'firmed_total' => array_sum($firmed) + array_sum($transport), 'counted_firmed' => $countedFirmed,
            'dollar' => $potential ? $countedFirmed / $potential : null,
            'realisation' => $listValue ? $ownFirmedForList / $listValue : null,
            'invoiced' => $invoiced, 'invoiced_total' => array_sum($invoiced),
            'to_invoice' => (float) DB::table('invoice_lines')->whereNull('deleted_at')->where('invoiced', false)->whereNull('credit_for_id')
                ->where('amount_to_invoice', '>', 0)->where('due_date', '<=', CarbonImmutable::today()->toDateString())->sum('amount_to_invoice'),
            'collected' => $collected, 'credit_notes' => $creditNotes,
            'tentative' => $tentative,
            'receivable' => (float) ($recv->open_amt ?? 0), 'overdue' => (float) ($recv->overdue_amt ?? 0),
            'clients' => array_slice($clients, 0, 10, true), 'client_count' => count($clients),
            'trend' => $trend,
            'no_rate' => array_values(array_filter($rows, fn ($r) => ! $r['rate'])),
        ];
    }

    /**
     * Per-machine rows summed by 'model' or 'category'. A category can mix models, so 'no_rate' counts its machines
     * without an End User rate and 'rated_firmed' leaves their income out (they have no potential to compare with).
     */
    private static function groupBy(array $rows, string $field, string $blank): array
    {
        $out = [];
        foreach ($rows as $r) {
            $k = $r[$field] ?: $blank;
            $out[$k] ??= ['name' => $k, 'units' => 0, 'no_rate' => 0, 'available' => 0, 'rented' => 0, 'firmed' => 0.0, 'rated_firmed' => 0.0, 'potential' => 0.0];
            $out[$k]['units']++;
            $out[$k]['no_rate'] += $r['rate'] ? 0 : 1;
            $out[$k]['rated_firmed'] += $r['rate'] ? $r['firmed'] : 0;
            foreach (['available', 'rented', 'firmed', 'potential'] as $f) {
                $out[$k][$f] += $r[$f];
            }
        }

        return array_values($out);
    }
}
