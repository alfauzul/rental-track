<?php

namespace App\Support;

use App\Billing\Billing;
use App\Models\BackCharge;
use App\Models\BillingLine;
use App\Models\InspectionReport;
use App\Models\JobRemark;
use App\Models\Machine;
use App\Models\Movement;
use App\Models\Payment;
use App\Models\RentalJob;
use App\Models\ServiceCall;
use App\Models\ServiceTask;
use App\Models\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Deleting a rental job (zul 29 Dec, update-149). An admin can delete any job, also one that has run and is invoiced. The page
 * lists every record of the job in Accounts and Service, and the admin ticks the ones to delete with it.
 *
 * - Always go with the job: its MOB / DEMOB, and invoice entries not issued yet (nothing is billed for a deleted job).
 * - Chosen one by one: issued invoices (their payments and credit notes go along), credit notes, backcharges, PM / PDI / RI and
 *   other reports, service calls, workshop tasks. What is not ticked stays, and shows its job number as "(deleted)".
 * - Nothing is erased. rental_jobs.deleted_with lists what went, so Restore brings back exactly that and nothing deleted earlier.
 * - Left alone: photos and PDFs on Drive, and hours already on timesheets.
 *
 * A new table that stores a job's records must be added to rows() and to delete() / restore().
 */
class JobDeletion
{
    /** Part of the page => module that opens it. */
    public const GROUPS = ['accounts' => 'accounts', 'charges' => 'back_charge', 'service' => 'service'];

    /** Columns of a credit note recorded on an invoice. */
    private const CN = ['cn_issued', 'cn_no', 'cn_date', 'cn_amount', 'cn_remarks'];

    /** A PDI this long before the MOB is not taken for this job's, when no earlier DEMOB says where to stop. */
    private const PDI_DAYS = 30;

    /** False until the update-149 SQL has run. */
    public static function ready(): bool
    {
        return Schema::hasColumn('rental_jobs', 'deleted_with');
    }

    /**
     * The job's records this person may see ('view') or delete ('edit'), by part of the page.
     *
     * @return array<string, Collection<string, object>>
     */
    public static function trail(RentalJob $job, Staff $me, string $level): array
    {
        $out = [];
        foreach (self::GROUPS as $group => $module) {
            $out[$group] = Access::allows($me, $module, $level) ? self::rows($job, $group) : collect();
        }

        return $out;
    }

    /** Records in parts this person may not change: how many stay in the app, by part. @return array<string, int> */
    public static function closed(RentalJob $job, Staff $me): array
    {
        $out = [];
        foreach (self::GROUPS as $group => $module) {
            if (! Access::allows($me, $module, 'edit') && ($n = self::rows($job, $group)->where('locked', false)->count())) {
                $out[$group] = $n;
            }
        }

        return $out;
    }

    /** @return Collection<string, object> key ("invoice:12") => row */
    private static function rows(RentalJob $job, string $group): Collection
    {
        return (match ($group) {
            'accounts' => self::accountRows($job),
            'charges' => self::chargeRows($job),
            'service' => self::serviceRows($job),
        })->keyBy('key');
    }

    /**
     * @param  bool  $locked  goes with the job, whatever is ticked
     * @param  ?string  $parent  key of the record it goes with (the credit note of an invoice)
     */
    private static function row(string $key, string $title, array $detail, ?float $amount, array $chip, string $url, bool $locked = false, ?string $parent = null, ?string $note = null): object
    {
        return (object) ['key' => $key, 'title' => $title, 'detail' => implode(' · ', array_filter($detail)), 'amount' => $amount, 'chip' => $chip,
            'url' => $url, 'locked' => $locked, 'parent' => $parent, 'note' => $note];
    }

    /** Not issued yet: To invoice entries, also manually added ones and Glide's. */
    private static function unissued(RentalJob $job): Collection
    {
        return BillingLine::where('job_id', $job->id)->whereNull('deleted_at')->whereNull('credit_for_id')->where('invoiced', false)->pluck('id');
    }

    private static function accountRows(RentalJob $job): Collection
    {
        $lines = BillingLine::where('job_id', $job->id)->whereNull('deleted_at')->orderBy('due_date')->orderBy('id')->get();
        $paid = Payment::whereIn('line_id', $lines->pluck('id'))->whereNull('deleted_at')->groupBy('line_id')->selectRaw('line_id, SUM(amount) total')->pluck('total', 'line_id');
        $credits = $lines->whereNotNull('credit_for_id');
        $period = fn ($l) => $l->period_start && $l->period_end ? $l->period_start->format('j M').' – '.$l->period_end->format('j M Y') : null;
        $creditRow = fn ($c, ?string $parent) => self::row('cn:'.$c->id, $c->cn_no ? 'Credit note '.$c->cn_no : 'Credit note to issue', [$c->cn_date?->format('j M Y'), $period($c)],
            $c->cn_amount !== null ? (float) $c->cn_amount : abs((float) $c->amount_to_invoice), $c->cn_no ? ['Issued', 'green'] : ['To issue', 'orange'], route('credit-notes.show', $c->id), false, $parent);

        $out = collect();
        foreach ($lines->whereNull('credit_for_id') as $l) {
            $got = (float) ($paid[$l->id] ?? 0);
            if (! $l->invoiced) {
                $out->push(self::row('invoice:'.$l->id, 'To invoice entry', [$l->due_date?->format('j M Y'), $period($l), $l->manual ? 'manually added' : null, $l->invoice_no ? 'invoice no. '.$l->invoice_no : null],
                    (float) $l->amount_to_invoice, ['Not issued', 'grey'], route('accounts.show', $l->id), true));

                continue;
            }
            $key = 'invoice:'.$l->id;
            $out->push(self::row($key, 'Invoice '.($l->invoice_no ?: '#'.$l->id), [($l->invoice_date ?? $l->due_date)?->format('j M Y'), $period($l)], (float) ($l->invoiced_amount ?? $l->amount_to_invoice),
                $l->payment_received ? ['Paid', 'green'] : ($got > 0 ? ['Partially paid', 'orange'] : ['Issued', 'orange']), route('accounts.show', $l->id), false, null,
                $got > 0 ? 'Its payment records (RM '.number_format($got, 2).') are deleted with it.' : null));
            $own = $credits->where('credit_for_id', $l->id);
            $own->each(fn ($c) => $out->push($creditRow($c, $key)));
            // A credit note entered straight on the invoice has no line of its own.
            if ($l->cn_issued && ! $own->contains(fn ($c) => $c->cn_no !== null && $c->cn_no === $l->cn_no)) {
                $out->push(self::row('cn:'.$l->id, 'Credit note '.($l->cn_no ?: '–'), [$l->cn_date?->format('j M Y')], (float) $l->cn_amount, ['Issued', 'green'], route('credit-notes.show', $l->id), false, $key));
            }
        }
        // Its invoice was deleted before, or is on another job.
        $credits->whereNotIn('credit_for_id', $lines->pluck('id'))->each(fn ($c) => $out->push($creditRow($c, null)));

        return $out;
    }

    private static function chargeRows(RentalJob $job): Collection
    {
        return BackCharge::where('job_id', $job->id)->whereNull('deleted_at')->orderBy('id')->get()->map(fn ($b) => self::row('charge:'.$b->id,
            'Backcharge'.($b->invoice_no ? ' '.$b->invoice_no : ''), [($b->invoice_date ?? $b->created_at)?->format('j M Y')], $b->amount !== null ? (float) $b->amount : null,
            $b->issued ? ['Invoiced', 'green'] : ['To issue', 'orange'], route('back-charges.show', $b)))->toBase();
    }

    private static function serviceRows(RentalJob $job): Collection
    {
        $lastPm = $job->machine?->lastPm()?->id;
        $out = collect();
        foreach (self::reports($job) as $r) {
            $pdi = $r->combinedPdi;
            $out->push(self::row('report:'.$r->id, (['receiving' => 'RI'][$r->kind] ?? (InspectionReport::KINDS[$r->kind] ?? 'Report')).' '.$r->report_no,
                [$r->workName(), $r->report_date?->format('j M Y'), $r->inspected_by_name, $r->when], null, $r->isDraft() ? ['Draft', 'grey'] : ['Completed', 'green'], route('service.reports.show', $r), false, null,
                implode(' ', array_filter([
                    $pdi ? 'PDI '.$pdi->report_no.', made from this PM, is deleted with it.' : null,
                    $r->job && (int) $r->job_id !== (int) $job->id ? 'It is linked to '.$r->job->number().' by its date.' : null,
                    $r->id === $lastPm ? 'This is the last PM of the machine: without it, the next PM date counts from the PM before.' : null,
                ])) ?: null));
        }
        foreach (ServiceCall::live()->where('job_id', $job->id)->orderBy('reported_at')->get() as $c) {
            [$label, $colour] = ServiceCall::STATES[$c->state()];
            $out->push(self::row('call:'.$c->id, 'Service call '.$c->number(), [$c->reported_at?->format('j M Y'), mb_strimwidth((string) Money::text($c->issue), 0, 90, '…')], null, [$label, $colour], route('service.calls.show', $c)));
        }
        foreach (ServiceTask::live()->where('job_id', $job->id)->orderBy('id')->get() as $t) {
            $out->push(self::row('task:'.$t->id, 'Workshop task', [$t->added_at?->format('j M Y'), mb_strimwidth((string) $t->item, 0, 90, '…')], null, $t->done ? ['Done', 'green'] : ['Open', 'orange'], route('service.tasks.show', $t)));
        }

        return $out;
    }

    /**
     * Reports made during the rental are linked to the job. The PDI before its MOB and the RI after its DEMOB fall outside the
     * rental dates, so they are found by the machine and the dates. A PDI made from a PM is listed as that PM, as it follows it.
     *
     * @return Collection<int, InspectionReport>
     */
    private static function reports(RentalJob $job): Collection
    {
        $found = InspectionReport::live()->where('job_id', $job->id)->get();
        $done = self::moves($job)->where('status', 'done')->whereNotNull('done_at');
        $others = fn (string $kind) => Movement::live()->where('machine_id', $job->machine_id)->where('kind', $kind)->where('status', 'done')
            ->where(fn ($q) => $q->whereNull('job_id')->orWhere('job_id', '!=', $job->id));
        $of = fn (string $kind) => InspectionReport::live()->completed()->where('machine_id', $job->machine_id)->where('kind', $kind);

        if ($job->machine_id && ($mob = $done->where('kind', 'mob')->sortBy('done_at')->first()?->done_at)) {
            $back = $others('demob')->where('done_at', '<=', $mob)->max('done_at');
            $from = $back ? CarbonImmutable::parse($back) : CarbonImmutable::parse($mob)->subDays(self::PDI_DAYS);
            $pdi = $of('pdi')->whereBetween(DB::raw('DATE(report_date)'), [$from->toDateString(), $mob->toDateString()])->orderByDesc('report_date')->first();
            $pdi && $found->push($pdi->setAttribute('when', 'before the MOB'));
        }
        if ($job->machine_id && ($demob = $done->where('kind', 'demob')->sortBy('done_at')->last()?->done_at)) {
            $next = $others('mob')->where('done_at', '>', $demob)->min('done_at');
            $ri = $of('receiving')->whereDate('report_date', '>=', $demob->toDateString())
                ->when($next, fn ($q) => $q->whereDate('report_date', '<=', substr($next, 0, 10)))->orderBy('report_date')->first();
            $ri && $found->push($ri->setAttribute('when', 'after the DEMOB'));
        }

        return $found->map(function ($r) {
            $pm = $r->combined_pm_id ? $r->combinedPm : null;

            return $pm && ! $pm->deleted_at ? $pm : $r;
        })->unique('id')->sortBy('report_date')->values();
    }

    /** The job's MOB / DEMOB; for a deleted job the ones deleted with it. */
    private static function moves(RentalJob $job): Collection
    {
        return Movement::where('job_id', $job->id)->where(fn ($q) => $q->whereNull('deleted_at')->when($job->deleted_at, fn ($w) => $w->orWhereIn('id', $job->deleted_with['moves'] ?? [])))->get();
    }

    /**
     * Deletes the job with what always goes along and the ticked records.
     *
     * @param  list<string>  $ticked  row keys; ones this person may not delete, or not of this job, are ignored
     * @return array{accounts: list<string>, count: int} titles of the accounts records deleted, and how many chosen records went
     */
    public static function delete(RentalJob $job, Staff $me, array $ticked = []): array
    {
        return DB::transaction(function () use ($job, $me, $ticked) {
            $job = RentalJob::whereKey($job->id)->whereNull('deleted_at')->lockForUpdate()->firstOrFail();
            $rows = collect(self::trail($job, $me, 'edit'))->flatMap(fn ($g, $group) => $g->map(fn ($r) => tap($r, fn ($r) => $r->group = $group)));
            $gone = $rows->filter(fn ($r) => $r->locked || in_array($r->key, $ticked, true) || ($r->parent && in_array($r->parent, $ticked, true)));
            $ids = fn (string $what) => $gone->keys()->filter(fn ($k) => str_starts_with($k, $what.':'))->map(fn ($k) => (int) substr($k, strlen($what) + 1))->values();
            $by = $me->name;
            $now = now();

            $moves = Movement::live()->where('job_id', $job->id)->pluck('id');
            // Entries not issued go whoever deletes the job: the billing would take them out anyway.
            $invoices = self::unissued($job)->merge($ids('invoice'))->unique();
            $lines = $invoices->merge(BillingLine::whereIn('id', $ids('cn'))->whereNotNull('credit_for_id')->pluck('id'))->unique()->values();
            $payments = Payment::whereIn('line_id', $invoices)->whereNull('deleted_at')->pluck('id');
            $reports = $ids('report');
            $reports = $reports->merge(InspectionReport::live()->whereIn('combined_pm_id', $reports)->pluck('id'))->unique()->values();
            $machine = $job->machine;
            $depot = $machine ? MachineCorrection::depotBefore($job, $machine) : null;

            $cns = self::clearCreditNotes($ids('cn'), $invoices, $by);
            $flagged = self::flagKept($job, $invoices, $by);
            Movement::whereIn('id', $moves)->update(['deleted_at' => $now]);
            BillingLine::whereIn('id', $lines)->update(['deleted_at' => $now, 'deleted_by' => $by, 'updated_by' => $by]);
            Payment::whereIn('id', $payments)->update(['deleted_at' => $now, 'deleted_by' => $by]);
            BackCharge::whereIn('id', $ids('charge'))->update(['deleted_at' => $now, 'updated_by' => $by, 'updated_at' => $now]);
            InspectionReport::whereIn('id', $reports)->update(['deleted_at' => $now]);
            ServiceCall::whereIn('id', $ids('call'))->update(['deleted_at' => $now]);
            ServiceTask::whereIn('id', $ids('task'))->update(['deleted_at' => $now]);
            if ($depot) {
                $machine->update(['depot_id' => $depot]);
            }
            self::syncHours($job, $reports);

            $job->update(['deleted_at' => $now, 'deleted_by' => $by, 'updated_by' => $by] + (self::ready() ? ['deleted_with' => [
                'moves' => $moves, 'lines' => $lines, 'payments' => $payments, 'cns' => $cns, 'flagged' => $flagged, 'charges' => $ids('charge'),
                'reports' => $reports, 'calls' => $ids('call'), 'tasks' => $ids('task'),
                // For the page of the deleted job: [part, title].
                'list' => $gone->map(fn ($r) => [$r->group, $r->title])->values(),
            ]] : []));
            JobRemark::create(['job_id' => $job->id, 'author' => $by, 'created_at' => $now, 'body' => 'Job deleted.']);

            return ['accounts' => $gone->whereIn('group', ['accounts', 'charges'])->pluck('title')->all(), 'count' => $gone->where('locked', false)->count()];
        });
    }

    /** Credit notes deleted while their invoice stays: off the invoice, so it is owed in full again. @return array<int, array> invoice id => what it said */
    private static function clearCreditNotes(Collection $ids, Collection $goneInvoices, string $by): array
    {
        $was = [];
        foreach (BillingLine::whereIn('id', $ids)->get() as $c) {
            $invoice = $c->credit_for_id ? BillingLine::whereNull('deleted_at')->find($c->credit_for_id) : $c;
            if (! $invoice || $goneInvoices->contains($invoice->id) || ! $invoice->cn_issued || $invoice->cn_no !== $c->cn_no) {
                continue;
            }
            $was[$invoice->id] = collect(self::CN)->mapWithKeys(fn ($f) => [$f => $invoice->getRawOriginal($f)])->all();
            $invoice->update(['cn_issued' => false, 'cn_no' => null, 'cn_date' => null, 'cn_amount' => null, 'cn_remarks' => null, 'updated_by' => $by]);
            $invoice->refreshPaid($by);
        }

        return $was;
    }

    /** Issued invoices that stay are put up for accounts to check, unless they carry another note. @return Collection<int, int> their ids */
    private static function flagKept(RentalJob $job, Collection $goneInvoices, string $by): Collection
    {
        // After a machine swap the billing of the replacement job reads the notes on this job's invoices.
        if ($job->replacement()->exists()) {
            return collect();
        }
        $kept = BillingLine::where('job_id', $job->id)->whereNull('deleted_at')->whereNull('credit_for_id')->where('invoiced', true)->whereNull('flag_note')
            ->whereNotIn('id', $goneInvoices)->pluck('id');
        BillingLine::whereIn('id', $kept)->update(['flag_at' => now(), 'flag_note' => 'The rental job '.$job->number().' of this invoice was deleted by '.$by.'. The invoice was kept.']);

        return $kept;
    }

    /** The machine's hourmeter goes back to its latest reading left. */
    private static function syncHours(RentalJob $job, iterable $reports): void
    {
        Machine::withTrashed()->whereIn('id', InspectionReport::whereIn('id', $reports)->pluck('machine_id')->push($job->machine_id)->filter()->unique())->get()->each->syncHourmeter();
    }

    /** Brings the job back with everything that was deleted with it. */
    public static function restore(RentalJob $job, Staff $me): void
    {
        DB::transaction(function () use ($job, $me) {
            $job = RentalJob::whereKey($job->id)->whereNotNull('deleted_at')->whereNotNull('deleted_with')->lockForUpdate()->firstOrFail();
            $with = $job->deleted_with;
            $by = $me->name;
            $job->update(['deleted_at' => null, 'deleted_by' => null, 'deleted_with' => null, 'updated_by' => $by]);

            Movement::whereIn('id', $with['moves'])->update(['deleted_at' => null]);
            if ($job->status === 'confirmed' && ($other = MachineCorrection::booked($job)->get($job->machine_id))) {
                throw ValidationException::withMessages(['job' => 'It cannot be restored: '.($job->machine->unit_id ?? 'the machine').' has been given to '.$other->number().' ('.($other->client->name ?? 'another job').') from '
                    .$other->start_date->format('j M').' to '.$other->end_date->format('j M Y').'.']);
            }
            if ($job->machine?->deleted_at && $job->status !== 'cancelled' && $job->outUntil()->gte(today())) {
                throw ValidationException::withMessages(['job' => 'Its machine '.$job->machine->unit_id.' was deleted from the fleet. Restore the machine first.']);
            }

            BillingLine::whereIn('id', $with['lines'])->update(['deleted_at' => null, 'deleted_by' => null, 'updated_by' => $by]);
            Payment::whereIn('id', $with['payments'])->update(['deleted_at' => null, 'deleted_by' => null]);
            BillingLine::whereIn('id', $with['flagged'])->where('flag_note', 'like', '% was deleted by %')->update(['flag_note' => null, 'flag_at' => null, 'flag_ack_at' => null, 'flag_ack_by' => null]);
            foreach ($with['cns'] as $id => $cn) {
                // Accounts may have entered another credit note since: that one stays.
                $invoice = BillingLine::whereNull('deleted_at')->where('cn_issued', false)->find($id);
                $invoice?->update($cn + ['updated_by' => $by]);
                $invoice?->refreshPaid($by);
            }
            BackCharge::whereIn('id', $with['charges'])->update(['deleted_at' => null, 'updated_by' => $by, 'updated_at' => now()]);
            InspectionReport::whereIn('id', $with['reports'])->update(['deleted_at' => null]);
            ServiceCall::whereIn('id', $with['calls'])->update(['deleted_at' => null]);
            ServiceTask::whereIn('id', $with['tasks'])->update(['deleted_at' => null]);

            $demob = Movement::live()->with('machine')->where('job_id', $job->id)->where('kind', 'demob')->where('status', 'done')->orderByDesc('done_at')->first();
            if ($demob && Depots::asked($demob) && ($depot = Depots::idOf($demob->to_location))) {
                Depots::arrived($demob, $depot);
            }
            self::syncHours($job, $with['reports']);
            JobRemark::create(['job_id' => $job->id, 'author' => $by, 'created_at' => now(), 'body' => 'Job restored.']);
            Billing::sync($job->fresh(['machine', 'client']));
        });
    }
}
