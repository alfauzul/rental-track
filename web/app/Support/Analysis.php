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
            ->orderBy('unit_id')->get(['id', 'unit_id', 'model', 'machine_type', 'own_date']);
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
     * Per-machine figures for the counted machines.
     *
     * @return array<int, array{id:int, unit:string, model:?string, type:string, available:int, rented:int, firmed:float, potential:float, rate:?float}>
     */
    public static function machines(CarbonImmutable $from, CarbonImmutable $to, bool $money = true): array
    {
        $machines = self::counted();
        $ids = $machines->pluck('id')->all();
        $jobs = RentalJob::live()->where('status', 'confirmed')->whereIn('machine_id', $ids)
            ->where('start_date', '<=', $to->toDateString())->get(['id', 'machine_id', 'start_date', 'end_date', 'rental_type', 'rate'])
            ->groupBy('machine_id');
        $firstJob = RentalJob::live()->where('status', 'confirmed')->whereIn('machine_id', $ids)
            ->groupBy('machine_id')->selectRaw('machine_id, MIN(start_date) AS first')->pluck('first', 'machine_id');
        $rates = $money ? self::rates() : [];

        $out = [];
        foreach ($machines as $m) {
            $start = $from;
            if ($m->own_date) {
                $joined = CarbonImmutable::parse($m->own_date);
                if (isset($firstJob[$m->id]) && CarbonImmutable::parse($firstJob[$m->id])->lt($joined)) {
                    $joined = CarbonImmutable::parse($firstJob[$m->id]);
                }
                $start = $joined->gt($from) ? $joined : $from;
            }
            $available = $start->gt($to) ? 0 : $start->diffInDays($to) + 1;

            // Days on hire, overlapping jobs (e.g. a swap) counted once.
            $days = [];
            $firmed = 0.0;
            foreach ($jobs[$m->id] ?? [] as $j) {
                $js = CarbonImmutable::parse($j->start_date)->max($start);
                $je = CarbonImmutable::parse($j->end_date)->min($to);
                for ($d = $js; $d->lte($je); $d = $d->addDay()) {
                    $days[$d->toDateString()] = true;
                }
                if ($money) {
                    $firmed += self::jobIncome($j, $from, $to);
                }
            }
            $rate = $rates[self::modelKey($m->model)]['end_user'] ?? null;
            $out[] = [
                'id' => $m->id, 'unit' => $m->unit_id, 'model' => $m->model, 'type' => $m->machine_type,
                'available' => $available, 'rented' => count($days), 'firmed' => round($firmed, 2), 'rate' => $rate ?: null,
                'potential' => $rate && $available ? self::monthlyValue($rate, $start, $to) : 0.0,
            ];
        }

        return $out;
    }

    /** Monthly rate over a stretch of days: full calendar months at the rate, part months pro rata. */
    public static function monthlyValue(float $rate, CarbonImmutable $from, CarbonImmutable $to): float
    {
        $sum = 0.0;
        for ($m = $from->startOfMonth(); $m->lte($to); $m = $m->addMonthNoOverflow()) {
            $s = $m->max($from);
            $e = $m->endOfMonth()->startOfDay()->min($to);
            $sum += $rate * ($s->diffInDays($e) + 1) / $m->daysInMonth;
        }

        return round($sum, 2);
    }

    /** A job's billed amount for the days that fall inside the range. */
    public static function jobIncome(RentalJob $job, CarbonImmutable $from, CarbonImmutable $to): float
    {
        if (CarbonImmutable::parse($job->end_date)->lt($from) || CarbonImmutable::parse($job->start_date)->gt($to)) {
            return 0.0;
        }
        $sum = 0.0;
        foreach (Billing::periods($job) as $p) {
            $sum += self::spread($p['amount'], $p['start'], $p['end'], $from, $to);
        }

        return $sum;
    }

    /** The part of an amount for [ps, pe] that falls in [from, to], spread evenly by day. */
    public static function spread(float $amount, CarbonImmutable $ps, CarbonImmutable $pe, CarbonImmutable $from, CarbonImmutable $to): float
    {
        $s = $ps->max($from);
        $e = $pe->min($to);
        if ($e->lt($s)) {
            return 0.0;
        }

        return $amount * ($s->diffInDays($e) + 1) / ($ps->diffInDays($pe) + 1);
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
        $months = self::monthKeys($from, $to);
        $trend = array_fill_keys($months, ['firmed' => 0.0, 'invoiced' => 0.0, 'potential' => 0.0, 'counted' => 0.0, 'rented' => 0, 'available' => 0]);
        $listValue = 0.0; // the same days at End User rates, for rate realisation
        foreach ($jobs as $j) {
            $own = ($owner[$j->machine_id] ?? 'own_fleet') === 'cross_rent' ? 'cross_rent' : 'own_fleet';
            if ($j->status === 'tentative') {
                $tentative += self::jobIncome($j, $from, $to);

                continue;
            }
            $jobSum = 0.0;
            foreach (Billing::periods($j) as $p) {
                foreach ($months as $mk) {
                    [$ms, $me] = self::monthBounds($mk, $from, $to);
                    $v = self::spread($p['amount'], $p['start'], $p['end'], $ms, $me);
                    if ($v) {
                        $jobSum += $v;
                        $firmed[$own] += $v;
                        $trend[$mk]['firmed'] += $v;
                        $name = $j->client->name ?? 'Unknown client';
                        $clients[$name] = ($clients[$name] ?? 0) + $v;
                    }
                }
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
                $listValue += self::jobIncome($listJob, $from, $to);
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
        foreach ($months as $mk) {
            [$ms, $me] = self::monthBounds($mk, $from, $to);
            foreach (self::machines($ms, $me) as $r) {
                $trend[$mk]['rented'] += $r['rented'];
                $trend[$mk]['available'] += $r['available'];
                $trend[$mk]['potential'] += $r['potential'];
                $trend[$mk]['counted'] += $r['firmed'];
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

        // By model.
        $models = [];
        foreach ($rows as $r) {
            $k = $r['model'] ?: 'No model';
            $models[$k] ??= ['model' => $k, 'units' => 0, 'available' => 0, 'rented' => 0, 'firmed' => 0.0, 'potential' => 0.0, 'rate' => $r['rate']];
            $models[$k]['units']++;
            foreach (['available', 'rented', 'firmed', 'potential'] as $f) {
                $models[$k][$f] += $r[$f];
            }
        }

        return [
            'rows' => $rows,
            'models' => array_values($models),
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

    /** "2026-01", "2026-02", ... for the months the range touches. */
    private static function monthKeys(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $out = [];
        for ($m = $from->startOfMonth(); $m->lte($to); $m = $m->addMonthNoOverflow()) {
            $out[] = $m->format('Y-m');
        }

        return $out;
    }

    private static function monthBounds(string $key, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $m = CarbonImmutable::parse($key.'-01');

        return [$m->max($from), $m->endOfMonth()->startOfDay()->min($to)];
    }
}
