<?php

namespace App\Http\Controllers;

use App\Support\Notify;
use App\Support\Readiness;
use App\Support\ReadyRules;
use App\Billing\Billing;
use App\Http\Controllers\Concerns\ListFilters;
use App\Models\BackCharge;
use App\Models\BillingLine;
use App\Models\Client;
use App\Models\JobRemark;
use App\Models\Machine;
use App\Models\MachineServiceDue;
use App\Models\Movement;
use App\Models\RentalJob;
use App\Models\Staff;
use App\Support\Access;
use App\Support\Availability;
use App\Support\JobDeletion;
use App\Support\MachineCorrection;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RentalController extends Controller
{
    use ListFilters;

    public const TABS = ['on_rent' => 'On rent', 'upcoming' => 'Upcoming', 'ended' => 'Ended', 'tentative' => 'Tentative'];

    /** Rental list columns that sort (?sort=key&dir=asc|desc). Default: newest logged first. */
    public const SORT = [
        'unit' => '(SELECT unit_id FROM machines WHERE machines.id = rental_jobs.machine_id)',
        'client' => '(SELECT name FROM clients WHERE clients.id = rental_jobs.client_id)',
        'site' => 'rental_jobs.site_name',
        'period' => 'rental_jobs.start_date',
        'end' => 'rental_jobs.end_date',
        'rate' => 'rental_jobs.rate',
        'job' => 'rental_jobs.id',
        'logged' => 'rental_jobs.created_at',
    ];

    public function index(Request $request)
    {
        // Deleted jobs are for admins, who can restore them (update-149).
        $tabs = self::TABS + ($request->user()->isAdmin() && JobDeletion::ready() ? ['deleted' => 'Deleted'] : []);
        $tab = array_key_exists($request->query('tab'), $tabs) ? $request->query('tab') : 'on_rent';
        $q = trim((string) $request->query('q'));
        $today = today()->toDateString();
        // Ended without a DEMOB done: stay in On rent, highlighted and on top, so sales update the end date (zul 25 Dec).
        $late = RentalJob::awaitingDemobIds();
        $out = RentalJob::onRentNow()->pluck('id');

        $jobs = ($tab === 'deleted' ? RentalJob::whereNotNull('deleted_at')->whereNotNull('deleted_with') : RentalJob::live())->with(['machine.serviceDue', 'client', 'movements'])
            ->when($tab === 'on_rent', fn ($w) => $w->whereIn('id', $out))
            ->when($tab === 'upcoming', fn ($w) => $w->where('status', 'confirmed')->where('start_date', '>', $today))
            // Started and no longer out: past the end date, or the DEMOB is done before it (update-147).
            ->when($tab === 'ended', fn ($w) => $w->where('status', 'confirmed')->where('start_date', '<=', $today)->whereNotIn('id', $out))
            ->when($tab === 'tentative', fn ($w) => $w->where('status', 'tentative'))
            ->when($q !== '', function ($w) use ($q) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%';
                $w->where(fn ($s) => $s->where('site_name', 'like', $like)
                    ->orWhere(fn ($p) => $p->where('mmhe', true)->where('mmhe_project', 'like', $like))
                    ->orWhereHas('machine', fn ($m) => $m->where('unit_id', 'like', $like)->orWhere('model', 'like', $like))
                    ->orWhereHas('client', fn ($c) => $c->where('name', 'like', $like))
                    ->orWhere('id', ltrim(preg_replace('/\D/', '', $q), '0') ?: 0));
            })
            ->tap(fn ($w) => $this->applySort($w, $request, Money::can() ? self::SORT : \Illuminate\Support\Arr::except(self::SORT, 'rate'), fn ($d) => $d
                ->when($tab === 'deleted', fn ($o) => $o->orderByDesc('rental_jobs.deleted_at'))
                ->when($tab === 'on_rent', fn ($o) => $o->orderByRaw('rental_jobs.end_date < ? DESC', [$today]))
                ->orderByDesc('rental_jobs.created_at')->orderByDesc('rental_jobs.id'), 'rental_jobs.id'))
            ->paginate(30)->withQueryString();

        $counts = [
            'on_rent' => $out->count(),
            'upcoming' => RentalJob::live()->where('status', 'confirmed')->where('start_date', '>', $today)->count(),
            'tentative' => RentalJob::live()->where('status', 'tentative')->count(),
        ] + (isset($tabs['deleted']) ? ['deleted' => RentalJob::whereNotNull('deleted_at')->whereNotNull('deleted_with')->count()] : []);

        $lateCount = $late->count();

        return view('rental.index', compact('jobs', 'tab', 'tabs', 'q', 'counts', 'lateCount'));
    }

    public function show(Request $request, RentalJob $job)
    {
        if ($job->deleted_at) {
            // Records kept in Accounts and Service still link here.
            $me = $request->user();

            return view('rental.deleted', ['job' => $job->load('machine', 'client'), 'left' => collect(JobDeletion::trail($job, $me, 'view'))->flatMap(fn ($rows) => $rows),
                'gone' => collect($job->deleted_with['list'] ?? [])->filter(fn ($r) => Access::allows($me, JobDeletion::GROUPS[$r[0]]))->pluck(1),
                'canRestore' => $me->isAdmin() && $job->deleted_with !== null && Access::opens($me, 'rental.restore')]);
        }
        $job->load(['machine.serviceDue', 'client', 'movements.driver', 'movements.vehicle', 'remarksLog', 'replacedJob.machine', 'replacement.machine']);
        $lines = Access::allows($request->user(), 'accounts') ? $job->invoiceLines()->get() : null;
        $charges = Access::allows($request->user(), 'back_charge')
            ? BackCharge::where('job_id', $job->id)->whereNull('deleted_at')->orderByDesc('created_at')->get() : null;

        $canSwap = $this->canSwap($job);
        $late = RentalJob::awaitingDemob()->whereKey($job->id)->exists();
        $canDates = self::canChangeDates($request->user(), $job);

        return view('rental.show', compact('job', 'lines', 'charges', 'canSwap', 'late', 'canDates'));
    }

    /**
     * A new job starts with the availability check: dates and model give the machines that are
     * rental ready, in service or on rental for that period. Picking one opens the form with the
     * machine and dates filled in; "skip" goes straight to the form.
     */
    public function create(Request $request)
    {
        $date = fn (string $key) => rescue(fn () => $request->filled($key) ? CarbonImmutable::parse($request->query($key))->startOfDay() : null, null, false);
        $start = $date('start');
        $end = $date('end');
        // Duplicate: ?copy={job} copies the job's details; only the machine (and dates) are picked again.
        $copy = $request->filled('copy') ? RentalJob::live()->with('client', 'machine')->find($request->integer('copy')) : null;

        if (! $request->filled('machine') && ! $request->boolean('skip')) {
            if ($copy && ! $start) {
                // Same length as the job copied; a job that started in the past is copied from today.
                $cs = CarbonImmutable::parse($copy->start_date)->startOfDay();
                $start = $cs->max(CarbonImmutable::today());
                $end ??= $start->addDays($cs->diffInDays(CarbonImmutable::parse($copy->end_date)->startOfDay()));
            }
            $start ??= CarbonImmutable::today();
            $end ??= $start->addMonthNoOverflow()->subDay();
            $error = $end->lt($start) ? 'The end date cannot be before the start date.' : null;
            $model = trim((string) $request->query('model', $copy && ! $request->has('start') ? ($copy->machine->model ?? '') : '')) ?: null;
            $unit = trim((string) $request->query('unit', '')) ?: null;
            $category = trim((string) $request->query('category', '')) ?: null;
            $owner = Availability::owner($request->query('owner'));
            $ready = $request->boolean('ready');
            $searched = ($request->has('start') || $copy) && ! $error;

            $view = $request->query('view') === 'calendar' ? 'calendar' : 'list';
            $data = ['start' => $start, 'end' => $end, 'model' => $model, 'error' => $error, 'searched' => $searched, 'view' => $view,
                'copy' => $copy, 'unit' => $unit, 'owner' => $owner, 'ready' => $ready, 'counts' => collect(), 'category' => $category, 'categories' => Availability::categories(), 'units' => Availability::units(), 'models' => Availability::models(), 'rows' => collect()];
            if ($searched && $view === 'list') {
                $rows = Availability::check($start, $end, $model, $unit, $owner, $category);
                // Counted before the filter, so the line above the list still says how many are left out.
                $data['counts'] = $rows->countBy('state');
                $data['rows'] = $ready ? $rows->where('state', 'ready')->values() : $rows;
            } elseif ($searched) {
                // Calendar: from the Monday a week before the start to two weeks after the end, whole weeks.
                $from = $start->startOfWeek(CarbonImmutable::MONDAY)->subWeek();
                $weeks = max(4, (int) ceil(($from->diffInDays($end->addWeeks(2)) + 1) / 7));
                $data += ['from' => $from, 'to' => $from->addWeeks(min($weeks, 26))->subDay()];
                $data['rows'] = \App\Http\Controllers\ScheduleController::rows($data['from'], $data['to'], $model, null, $unit, $owner, $category, $ready ? [$start, $end] : null);
            }

            return view('rental.availability', $data);
        }

        $job = new RentalJob(['status' => 'confirmed', 'rental_type' => 'monthly', 'transport' => 'delivery',
            'start_date' => $start ?? today(), 'end_date' => $end, 'machine_id' => $request->integer('machine') ?: null]);
        if ($copy) {
            // Everything but the machine, the MOB/DEMOB dates (follow the new dates) and the sales PIC (creator rule).
            $job->fill($copy->only(['rental_type', 'rate', 'transport', 'transport_charge', 'site_name', 'site_address',
                'site_map_url', 'site_pic_name', 'site_pic_phone', 'remarks', 'mmhe', 'mmhe_project']));
            $job->start_date ??= $copy->start_date;
            $job->end_date ??= $copy->end_date;
        }

        return view('rental.form', ['job' => $job, 'copy' => $copy, 'clientName' => $copy?->client?->name ?? (trim((string) $request->query('client', '')) ?: null),
            'availabilityBack' => route('rental.create', array_filter([
                'start' => $start?->toDateString(), 'end' => $end?->toDateString(), 'model' => $request->query('model'), 'category' => $request->query('category'), 'ready' => $request->boolean('ready') ? 1 : null, 'copy' => $copy?->id,
            ])), ...$this->formLists()]);
    }

    public function edit(RentalJob $job)
    {
        abort_if($job->deleted_at, 404);

        return view('rental.form', ['job' => $job->load('client', 'machine'), 'canSwap' => $this->canSwap($job),
            'canDates' => self::canChangeDates(request()->user(), $job), ...$this->formLists()]);
    }

    public function store(Request $request)
    {
        $job = new RentalJob(['created_by' => $request->user()->name]);

        return $this->save($request, $job);
    }

    public function update(Request $request, RentalJob $job)
    {
        abort_if($job->deleted_at, 404);

        return $this->save($request, $job);
    }

    public function remark(Request $request, RentalJob $job)
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:2000']]);
        JobRemark::create(['job_id' => $job->id, 'author' => $request->user()->name, 'body' => $data['body'], 'created_at' => now()]);

        return redirect()->route('rental.show', $job)->with('status', 'Remark added.');
    }

    /**
     * Without being an admin, only the job's sales PIC can delete it (zul, 17 Dec), and only before it starts (upcoming,
     * tentative or cancelled) with nothing done on it yet: no MOB done and no invoice recorded.
     * Its planned MOB/DEMOB and billing lines go with it.
     */
    public static function deleteBlocker(RentalJob $job, ?Staff $me = null): ?string
    {
        if ($job->deleted_at) {
            return 'This job is already deleted.';
        }
        $pic = trim((string) $job->sales_pic);
        if (! $me || $pic === '' || (strcasecmp($pic, trim($me->name)) !== 0 && strcasecmp($pic, (string) $me->email) !== 0)) {
            return 'Only the sales PIC of this job ('.($pic ?: 'not set').') can delete it.';
        }
        if (! in_array($job->phase(), ['upcoming', 'tentative', 'cancelled'], true)) {
            return 'Only jobs that haven\'t started yet can be deleted.';
        }
        if (Movement::live()->where('job_id', $job->id)->where('status', 'done')->exists()) {
            return 'This job has a MOB or DEMOB marked done, so it can\'t be deleted.';
        }
        if ($job->invoiceLines()->where(fn ($w) => $w->where('invoiced', true)->orWhere('payment_received', true))->exists()) {
            return 'This job has an invoice recorded, so it can\'t be deleted.';
        }

        return null;
    }

    /** Admins: what the job left in Accounts and Service, to tick what goes with it (zul 29 Dec, update-149). */
    public function deleteForm(Request $request, RentalJob $job)
    {
        abort_if($job->deleted_at, 404);
        abort_unless($request->user()->isAdmin(), 403, 'Only an admin can delete this job.');
        if (! JobDeletion::ready()) {
            return redirect()->route('rental.edit', $job)->with('error', 'Please run update-149-delete-rental-job.sql in phpMyAdmin first.');
        }

        return view('rental.delete', ['job' => $job->load('machine', 'client', 'movements', 'replacement'), 'trail' => JobDeletion::trail($job, $request->user(), 'edit'),
            'closed' => JobDeletion::closed($job, $request->user()), 'out' => RentalJob::onRentNow()->whereKey($job->id)->exists()]);
    }

    public function destroy(Request $request, RentalJob $job)
    {
        abort_if($job->deleted_at, 404);
        $me = $request->user();
        if (! $me->isAdmin() && ($why = self::deleteBlocker($job, $me))) {
            return back()->with('error', $why);
        }
        if ($me->isAdmin() && ! JobDeletion::ready()) {
            return redirect()->route('rental.edit', $job)->with('error', 'Please run update-149-delete-rental-job.sql in phpMyAdmin first.');
        }
        $data = $request->validate(['records' => ['nullable', 'array'], 'records.*' => ['string', 'max:40']]);
        [$number, $unit, $by] = [$job->number(), $job->machine->unit_id ?? '–', $me->name];
        $waiting = self::toInvoice($job);
        $done = JobDeletion::delete($job, $me, $me->isAdmin() ? $data['records'] ?? [] : []);

        Notify::send('rental_deleted', 'Rental job '.$number.' deleted by '.$by,
            $unit.' for '.($job->client->name ?? '–').' · '.RentalJob::day($job->start_date).' to '.RentalJob::day($job->end_date),
            route('rental.show', $job), $me);
        if ($n = max($waiting, count($done['accounts']))) {
            $titles = $done['accounts'];
            Notify::send('accounts_deleted', $n.' accounts '.($n === 1 ? 'record' : 'records').' for '.$unit.' deleted with rental job '.$number.' by '.$by,
                implode(' · ', array_filter([$job->client->name ?? null, implode(', ', array_slice($titles, 0, 5)).(count($titles) > 5 ? ' and '.(count($titles) - 5).' more' : '')])), route('rental.show', $job), $me);
        }

        return redirect()->route('rental', $me->isAdmin() ? ['tab' => 'deleted'] : ['tab' => 'upcoming'])
            ->with('status', $number.' ('.$unit.') deleted'.($me->isAdmin() && $done['count'] ? ' with '.$done['count'].' '.($done['count'] === 1 ? 'record' : 'records') : '').'.'.($me->isAdmin() ? ' You can restore it from here.' : ''));
    }

    /** Back as it was, with the records deleted together with it. */
    public function restore(Request $request, RentalJob $job)
    {
        abort_unless($job->deleted_at && $job->deleted_with !== null, 404);
        abort_unless($request->user()->isAdmin(), 403, 'Only an admin can restore a job.');
        try {
            JobDeletion::restore($job, $request->user());
        } catch (ValidationException $e) {
            return redirect()->route('rental.show', $job)->with('error', $e->getMessage());
        }

        return redirect()->route('rental.show', $job)->with('status', $job->fresh()->number().' is back, with the records that were deleted with it.');
    }

    /** The job's sales PIC (by name or email) or an admin may change its start and end dates. */
    public static function canChangeDates(?Staff $me, RentalJob $job): bool
    {
        if (! $me) {
            return false;
        }
        $pic = trim((string) $job->sales_pic);

        return $me->isAdmin() || ($pic !== '' && (strcasecmp($pic, trim($me->name)) === 0 || strcasecmp($pic, (string) $me->email) === 0));
    }

    /** Changes the start or the end date. An earlier end date makes credit notes for invoices already issued. */
    public function changeDates(Request $request, RentalJob $job)
    {
        abort_if($job->deleted_at, 404);
        abort_unless(self::canChangeDates($request->user(), $job), 403, 'Only the sales PIC of this job can change its dates.');
        $data = $request->validate([
            'field' => ['required', 'in:start,end'],
            'date' => ['required', 'date'],
            'confirm_early' => ['nullable', 'boolean'],
        ]);
        $new = CarbonImmutable::parse($data['date'])->startOfDay();
        $oldStart = CarbonImmutable::parse($job->start_date);
        $oldEnd = CarbonImmutable::parse($job->end_date);
        $by = $request->user()->name;
        [$start, $end] = $data['field'] === 'start' ? [$new, $oldEnd] : [$oldStart, $new];

        if ($new->equalTo($data['field'] === 'start' ? $oldStart : $oldEnd)) {
            return back()->with('error', 'That is already the '.$data['field'].' date.');
        }
        if ($end->lt($start)) {
            return back()->with('error', 'The end date cannot be before the start date.');
        }
        if ($data['field'] === 'end' && $new->lt($oldEnd) && ! $request->boolean('confirm_early')) {
            return back()->with('error', 'The new end date is earlier than the current end date. For early DEMOB, a CN will be generated. Choose the date again and confirm.');
        }
        if ($job->status === 'confirmed') {
            // Already back (DEMOB done): only the days the machine was out count against its other bookings.
            $until = ($back = $job->backOn()) ? $end->min($back->subDay())->max($start) : $end;
            $clash = RentalJob::holding($start, $until)->with('client')->where('machine_id', $job->machine_id)->where('id', '!=', $job->id)->first();
            if ($clash) {
                return back()->with('error', 'The machine is booked from '.$clash->start_date->format('j M').' to '.$clash->end_date->format('j M Y').' ('.($clash->client->name ?? 'another job').', '.$clash->number().').');
            }
        }

        $waiting = self::toInvoice($job);
        $added = 0;
        $credits = DB::transaction(function () use ($job, $data, $new, $oldStart, $oldEnd, $start, $end, $by, &$added) {
            $values = ['start_date' => $start->toDateString(), 'end_date' => $end->toDateString(), 'updated_by' => $by];
            // Planned MOB/DEMOB dates follow when they were on the old date (or now fall outside the rental).
            if ($data['field'] === 'start' && (! $job->mob_date || $job->mob_date->equalTo($oldStart) || $job->mob_date->gt($end))) {
                $values['mob_date'] = $start->toDateString();
            }
            if ($data['field'] === 'end' && (! $job->demob_date || $job->demob_date->equalTo($oldEnd) || $job->demob_date->gt($end))) {
                $values['demob_date'] = $end->toDateString();
            }
            $job->update($values);
            $this->syncMovements($job);
            $label = $data['field'] === 'start' ? 'start' : 'end';
            $old = $data['field'] === 'start' ? $oldStart : $oldEnd;
            JobRemark::create(['job_id' => $job->id, 'author' => $by, 'created_at' => now(),
                'body' => 'This is an autogenerated remarks : The '.$label.' date was changed from '.$old->format('F j, Y').' to '.$new->format('F j, Y').'.']);
            $credits = $data['field'] === 'end' && $new->lt($oldEnd) ? Billing::creditEarlyEnd($job, $oldEnd, $new, $by) : [];
            $added = Billing::sync($job->fresh(['machine', 'client']));

            return $credits;
        });

        self::tellEntriesGone($job, $waiting, 'its '.$data['field'].' date was changed', $request->user());
        $msg = ($data['field'] === 'start' ? 'Start' : 'End').' date changed to '.$new->format('j M Y').'.';
        if ($credits) {
            $msg .= ' '.count($credits).' credit '.(count($credits) === 1 ? 'note' : 'notes')
                .(Money::can() ? ' (RM '.number_format(-array_sum(array_map(fn ($c) => (float) $c->amount_to_invoice, $credits)), 2).')' : '').' sent to accounts to check.';
        }
        if ($added) {
            $msg .= ' '.$added.' new '.($added === 1 ? 'entry' : 'entries').' added to To invoice.';
        }

        return redirect()->route('rental.edit', $job)->with('status', $msg);
    }

    public const SITE_FIELDS = ['site_name' => 'site', 'site_address' => 'address', 'site_map_url' => 'map link', 'site_pic_name' => 'site PIC', 'site_pic_phone' => 'PIC phone'];

    /**
     * Anyone who can open the job may update its site (zul 20 Dec, update-60). When it isn't the
     * sales PIC, the site section shows "Site last updated by ..." until the job is next saved
     * with site changes through its Edit form.
     */
    public function updateSite(Request $request, RentalJob $job)
    {
        abort_if($job->deleted_at, 404);
        $data = $request->validate([
            'site_name' => ['nullable', 'string', 'max:255'],
            'site_address' => ['nullable', 'string', 'max:2000'],
            'site_map_url' => ['nullable', 'url:http,https', 'max:500'],
            'site_pic_name' => ['nullable', 'string', 'max:255'],
            'site_pic_phone' => ['nullable', 'string', 'max:255'],
        ], ['site_map_url.url' => 'The map link must be a web link (https://...).']);
        if (! \Illuminate\Support\Facades\Schema::hasColumn('rental_jobs', 'site_updated_by')) {
            return back()->with('error', 'Please run update-60-site-updated-by.sql in phpMyAdmin first.');
        }

        $changed = array_keys(array_filter(self::SITE_FIELDS, fn ($l, $f) => trim((string) ($data[$f] ?? '')) !== trim((string) $job->{$f}), ARRAY_FILTER_USE_BOTH));
        if (! $changed) {
            return redirect()->route('rental.show', $job)->with('status', 'No change to the site.');
        }
        $me = $request->user();
        $pic = trim((string) $job->sales_pic);
        $isPic = $pic !== '' && (strcasecmp($pic, trim($me->name)) === 0 || strcasecmp($pic, (string) $me->email) === 0);

        DB::transaction(function () use ($job, $data, $me, $isPic, $changed) {
            $job->update($data + [
                'site_updated_by' => $isPic ? null : $me->name,
                'site_updated_at' => $isPic ? null : now(),
                'updated_by' => $me->name,
            ]);
            $this->syncMovements($job);
            JobRemark::create(['job_id' => $job->id, 'author' => $me->name, 'created_at' => now(),
                'body' => 'This is an autogenerated remarks : Site updated ('.implode(', ', array_map(fn ($f) => self::SITE_FIELDS[$f], $changed)).').']);
        });

        return redirect()->route('rental.show', $job)->with('status', 'Site updated.');
    }

    public function updateRemark(Request $request, RentalJob $job, JobRemark $remark)
    {
        abort_if((int) $remark->job_id !== (int) $job->id || $remark->deleted_at, 404);
        abort_unless($remark->canEdit($request->user()), 403);
        $data = $request->validate(['body' => ['required', 'string', 'max:2000']]);
        $remark->update(['body' => Money::restore($data['body'], $remark->body, 'body'), 'edited_at' => now(), 'edited_by' => $request->user()->name]);

        return redirect()->route('rental.show', $job)->with('status', 'Remark updated.');
    }

    private function save(Request $request, RentalJob $job)
    {
        // Client and machine are set when the job is made. Afterwards the client stays, and the machine
        // only changes through a machine swap (breakdown), because both drive the billing.
        $creating = ! $job->exists;
        if (! $creating) {
            // Start and end dates change only through "Change date" (sales PIC), because of billing.
            $request->merge(['start_date' => $job->start_date->toDateString(), 'end_date' => $job->end_date->toDateString()]);
        }
        $copyOf = $creating && $request->filled('duplicate_of') ? RentalJob::live()->find($request->integer('duplicate_of')) : null;
        // Without Accounts access the form does not show the rate of an existing or copied job: it stays as it is (update-105).
        $from = $creating ? $copyOf : $job;
        $keep = $from && ! Money::can() ? $from->only(['rental_type', 'rate', 'transport_charge']) : [];
        $request->merge($keep);
        $data = $request->validate([
            'client_name' => [Rule::requiredIf($creating), 'nullable', 'string', 'max:255'],
            'machine_id' => [Rule::requiredIf($creating), 'nullable', 'integer', Machine::existsRule($job->machine_id)],
            'status' => ['required', Rule::in(array_keys(RentalJob::STATUSES))],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'mob_date' => ['nullable', 'date'],
            'demob_date' => ['nullable', 'date', 'after_or_equal:mob_date'],
            'rental_type' => ['required', Rule::in(array_keys(RentalJob::TYPES))],
            'rate' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'transport' => ['nullable', Rule::in(array_keys(RentalJob::TRANSPORT))],
            'transport_charge' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'site_name' => ['nullable', 'string', 'max:255'],
            'site_address' => ['nullable', 'string', 'max:2000'],
            'site_map_url' => ['nullable', 'url:http,https', 'max:500'],
            'site_pic_name' => ['nullable', 'string', 'max:255'],
            'site_pic_phone' => ['nullable', 'string', 'max:255'],
            'sales_pic' => ['nullable', 'string', 'max:255'],
            'remarks' => ['nullable', 'string', 'max:5000'],
            'mmhe' => ['nullable', 'boolean'],
            'mmhe_project' => ['nullable', 'required_if_accepted:mmhe', 'string', 'max:255'],
        ], ['mmhe_project.required_if_accepted' => 'Enter the MMHE Project Name.', 'end_date.after_or_equal' => 'The end date cannot be before the start date.', 'site_map_url.url' => 'The map link must be a web link (https://...).']);
        $data['remarks'] = Money::restore($data['remarks'] ?? null, $from?->remarks, 'remarks');
        if ($request->has('mmhe')) {
            $data['mmhe'] = $request->boolean('mmhe');
        }
        if (! ($data['mmhe'] ?? false)) {
            unset($data['mmhe_project']); // Unticked: the last project name stays, ready for when it is ticked again.
        }
        if (! $creating) {
            $data['machine_id'] = $job->machine_id;
            unset($data['client_name']);
            // Once a job exists only an admin changes its sales PIC (the PIC decides its dates).
            if (! $request->user()->isAdmin()) {
                $data['sales_pic'] = $job->sales_pic;
            }
        } elseif (! $request->user()->isAdmin() || blank($data['sales_pic'] ?? null)) {
            // A new job's sales PIC is whoever creates it; an admin may name someone else.
            $data['sales_pic'] = $request->user()->name;
        }

        // PM due or overdue doesn't stop a booking (PM can be done at site); the job is highlighted instead.
        // A job already back keeps its dates while the machine may be out on its next job: nothing to check when only its details change.
        if ($data['status'] === 'confirmed' && ($creating || $job->status !== 'confirmed' || ! $job->backOn())) {
            $clash = RentalJob::holding($data['start_date'], $data['end_date'])->with('client')->where('machine_id', $data['machine_id'])
                ->where('id', '!=', $job->id ?? 0)->first();
            if ($clash) {
                throw ValidationException::withMessages(['machine_id' => 'This machine is already booked from '.$clash->start_date->format('j M').' to '.$clash->end_date->format('j M Y').' ('.($clash->client->name ?? 'another job').', '.$clash->number().').']);
            }
        }

        if ($creating) {
            $client = Client::live()->where('name', trim($data['client_name']))->first()
                ?? Client::create(['name' => trim($data['client_name']), 'sales_pic' => $data['sales_pic'] ?? null]);
            unset($data['client_name']);
            $data['client_id'] = $client->id;
        }
        $data['mob_date'] ??= $data['start_date'];
        $data['demob_date'] ??= $data['end_date'];
        $data['transport_charge'] ??= 0;
        $data['updated_by'] = $request->user()->name;
        // A site change through the job's Edit form clears the "Site last updated by" note (update-60).
        if (! $creating && $job->site_updated_by !== null
            && collect(array_keys(self::SITE_FIELDS))->contains(fn ($f) => trim((string) ($data[$f] ?? '')) !== trim((string) $job->{$f}))) {
            $data['site_updated_by'] = null;
            $data['site_updated_at'] = null;
        }

        $waiting = $creating ? 0 : self::toInvoice($job);
        try {
            DB::transaction(function () use ($job, $data, $copyOf, $request) {
                $job->fill($data)->save();
                if ($copyOf) {
                    JobRemark::create(['job_id' => $job->id, 'author' => $request->user()->name, 'created_at' => now(),
                        'body' => 'Duplicated from '.$copyOf->number().' ('.($copyOf->machine->unit_id ?? '–').').']);
                }
                $this->syncMovements($job);
                Billing::sync($job->fresh(['machine', 'client']));
            });
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'overdue for service')) {
                // The database rule from before update 32 is still there: update-32 SQL not run yet.
                throw ValidationException::withMessages(['machine_id' => 'The server still refuses PM-overdue machines. Please run update-32-pm-bookable-inactive.sql in phpMyAdmin.']);
            }
            throw $e;
        }

        if ($creating) {
            $job->loadMissing('machine', 'client');
            Notify::send('rental_new', 'New rental job '.$job->number().' created by '.$request->user()->name,
                ($job->machine->unit_id ?? '–').' for '.($job->client->name ?? '–').' · '.RentalJob::day($job->start_date).' to '.RentalJob::day($job->end_date),
                route('rental.show', $job), $request->user());
        } else {
            self::tellEntriesGone($job, $waiting, $job->status === 'confirmed' ? 'the job was changed' : 'the job was set to '.RentalJob::STATUSES[$job->status], $request->user());
        }

        return redirect()->route('rental.show', $job)->with('status', $job->wasRecentlyCreated ? 'Rental job created.' : 'Rental job saved.');
    }

    /** Entries of the job waiting in To invoice. */
    private static function toInvoice(RentalJob $job): int
    {
        return BillingLine::where('job_id', $job->id)->whereNull('deleted_at')->whereNull('credit_for_id')->where('invoiced', false)->count();
    }

    /** Changing a job can take its entries out of To invoice (cancelled, tentative, shorter dates): accounts are told (update-107). */
    private static function tellEntriesGone(RentalJob $job, int $before, string $why, Staff $by): void
    {
        $gone = $before - self::toInvoice($job);
        if ($gone > 0) {
            $job->loadMissing('machine', 'client');
            Notify::send('accounts_deleted', ($gone === 1 ? 'To invoice entry' : $gone.' To invoice entries').' for '.($job->machine->unit_id ?? 'a machine').' removed: '.$why.' by '.$by->name,
                $job->number().' · '.($job->client->name ?? '–'), route('rental.show', $job), $by);
        }
    }

    public const SWAP_WARNING = 'This action will end the rental of the current machine until today, and set a new rental for the '
        .'replacement machine, with start date is the day after the swap date, and the end date follows the end date of the current rental job.';

    /** The wrong machine was picked for the job (update-146). Same people as the dates: the sales PIC and admins. Ended and invoiced jobs too. */
    public static function canCorrect(?Staff $me, RentalJob $job): bool
    {
        return ! $job->deleted_at && $job->status !== 'cancelled' && self::canChangeDates($me, $job);
    }

    public function correctForm(Request $request, RentalJob $job)
    {
        abort_if($job->deleted_at || $job->status === 'cancelled', 404);
        abort_unless(self::canCorrect($request->user(), $job), 403, 'Only the sales PIC of this job or an admin can correct its machine.');

        return view('rental.correct', [
            'job' => $job->load('machine', 'client'), 'counts' => MachineCorrection::counts($job), 'booked' => MachineCorrection::booked($job),
            // Inactive ones too: the job may be long past.
            'machines' => Machine::where('id', '!=', $job->machine_id)->orderBy('unit_id')->get(),
        ]);
    }

    public function correct(Request $request, RentalJob $job)
    {
        abort_if($job->deleted_at || $job->status === 'cancelled', 404);
        abort_unless(self::canCorrect($request->user(), $job), 403, 'Only the sales PIC of this job or an admin can correct its machine.');
        $data = $request->validate([
            'machine_id' => ['required', 'integer', Rule::notIn([$job->machine_id]), Machine::existsRule()],
            'reason' => ['nullable', 'string', 'max:500'],
        ], ['machine_id.required' => 'Choose the machine that was delivered.', 'machine_id.not_in' => 'That is already the machine of this job.']);
        if ($other = MachineCorrection::booked($job)->get((int) $data['machine_id'])) {
            throw ValidationException::withMessages(['machine_id' => 'This machine is already booked from '.$other->start_date->format('j M').' to '.$other->end_date->format('j M Y').' ('.($other->client->name ?? 'another job').', '.$other->number().'). Correct that job first.']);
        }
        $was = $job->machine->unit_id ?? '–';
        $new = Machine::findOrFail($data['machine_id']);
        MachineCorrection::apply($job, $new, trim((string) ($data['reason'] ?? '')) ?: null, $request->user()->name);

        return redirect()->route('rental.show', $job)->with('status', 'Machine corrected from '.$was.' to '.$new->unit_id.'.');
    }

    /** Machine swap after a breakdown: step 1 is the warning to acknowledge, step 2 picks the replacement. */
    public function swapForm(Request $request, RentalJob $job)
    {
        abort_if($job->deleted_at || ! $this->canSwap($job), 404);
        $job->load('machine', 'client');
        $date = today()->max($job->start_date)->min($job->end_date->copy()->subDay());

        return view('rental.swap', [
            'job' => $job, 'date' => $date, 'acknowledged' => $request->boolean('ack'),
            'machines' => $request->boolean('ack') ? $this->readyMachines($job, $date->copy()->addDay()) : collect(),
        ]);
    }

    public function swap(Request $request, RentalJob $job)
    {
        abort_if($job->deleted_at || ! $this->canSwap($job), 404);
        $data = $request->validate([
            'swap_date' => ['required', 'date', 'after_or_equal:'.$job->start_date->toDateString(), 'before:'.$job->end_date->toDateString()],
            'machine_id' => ['required', 'integer'],
            'reason' => ['nullable', 'string', 'max:500'],
        ], [
            'machine_id.required' => 'Pick the replacement machine.',
            'swap_date.after_or_equal' => 'The swap date must be within the rental period.',
            'swap_date.before' => 'The swap date must be before the last day of the rental, so the replacement has at least one day.',
        ]);
        $date = CarbonImmutable::parse($data['swap_date']);
        $new = $this->readyMachines($job, $date->addDay())->firstWhere('id', (int) $data['machine_id']);
        if (! $new) {
            throw ValidationException::withMessages(['machine_id' => 'That machine is not rental-ready for these dates. Pick another from the list.']);
        }

        $old = $job->machine;
        $by = $request->user()->name;
        $note = 'Machine ID '.($old->unit_id ?? '?').' is swapped with machine ID '.$new->unit_id.' due to breakdown'
            .' (from '.$date->format('j M Y').').'.(! empty($data['reason']) ? ' '.$data['reason'] : '');

        $replacement = DB::transaction(function () use ($job, $new, $date, $by, $note) {
            $originalEnd = $job->end_date->toDateString();
            $originalDemob = $job->demob_date?->toDateString();

            $replacement = $job->replicate(['glide_row_id', 'last_alert_date', 'glide_end_date', 'created_at', 'updated_at', 'deleted_at', 'deleted_by', 'mob_date', 'demob_date']);
            // The broken-down machine is billed up to and including the swap date; the replacement from the next day.
            $start = $date->addDay()->toDateString();
            $replacement->fill([
                'machine_id' => $new->id, 'start_date' => $start, 'end_date' => $originalEnd,
                'mob_date' => $date->toDateString(), 'demob_date' => max($originalDemob ?? $originalEnd, $start),
                'replaced_job_id' => $job->id, 'created_by' => $by, 'updated_by' => $by,
            ])->save();

            $job->update(['end_date' => $date->toDateString(), 'demob_date' => $date->toDateString(), 'updated_by' => $by]);
            $this->syncMovements($job);
            $this->syncMovements($replacement);

            // Invoices already issued for the broken-down machine from the swap date on may need amending.
            BillingLine::where('job_id', $job->id)->whereNull('deleted_at')->where('invoiced', true)
                ->where(fn ($q) => $q->where('period_end', '>=', $date->toDateString())->orWhere('due_date', '>=', $date->toDateString()))
                ->update(['flag_note' => $note, 'flag_at' => now(), 'flag_ack_at' => null, 'flag_ack_by' => null]);

            Billing::sync($job->fresh(['machine', 'client']));
            Billing::sync($replacement->fresh(['machine', 'client']));
            JobRemark::create(['job_id' => $job->id, 'author' => $by, 'created_at' => now(), 'body' => $note.' Continues as '.$replacement->number().'.']);
            JobRemark::create(['job_id' => $replacement->id, 'author' => $by, 'created_at' => now(), 'body' => $note.' Replaces '.$job->number().'.']);

            return $replacement;
        });

        return redirect()->route('rental.show', $replacement)->with('status', 'Machine swapped. '.$new->unit_id.' now continues this rental; '.$job->number().' ends on '.$date->format('j M Y').'.');
    }

    private function canSwap(RentalJob $job): bool
    {
        return $job->status === 'confirmed' && $job->end_date->gt($job->start_date) && $job->end_date->gte(today()->subDays(31));
    }

    /** Machines for the rest of the job: active, not held by open work (Settings > Service), free from the swap date to the end date. PM due is allowed. */
    private function readyMachines(RentalJob $job, \DateTimeInterface $from)
    {
        $busy = RentalJob::holding($from, $job->end_date)->where('id', '!=', $job->id)
            ->pluck('machine_id')
            ->merge(ReadyRules::on('demob') ? RentalJob::awaitingDemob()->pluck('machine_id') : []); // ended, but still out

        return Machine::rentable()->with('serviceDue')->where('id', '!=', $job->machine_id)->whereNotIn('id', $busy)
            ->whereNotIn('id', array_keys(Readiness::openWork()))
            ->orderBy('unit_id')->get()->values();
    }

    /** Keep the planned MOB and DEMOB in step with the job. Done ones are history and stay as they are. */
    private function syncMovements(RentalJob $job): void
    {
        foreach (['mob' => 'mob_date', 'demob' => 'demob_date'] as $kind => $field) {
            $m = Movement::live()->where('job_id', $job->id)->where('kind', $kind)->orderByDesc('id')->first();
            if ($m && $m->status === 'done') {
                continue;
            }
            $values = [
                'machine_id' => $job->machine_id, 'planned_date' => $job->{$field}, 'transport' => $job->transport,
                'status' => $job->status === 'cancelled' ? 'cancelled' : 'planned',
                $kind === 'mob' ? 'to_location' : 'from_location' => $job->site_name,
            ];
            $m ? $m->update($values) : Movement::create(['job_id' => $job->id, 'kind' => $kind] + $values);
        }
    }

    private function formLists(): array
    {
        $machines = Machine::rentable()->with('serviceDue')->orderBy('unit_id')->get();

        return [
            'machines' => $machines,
            'clients' => Client::live()->orderBy('name')->pluck('name'),
            'salesPics' => RentalJob::whereNotNull('sales_pic')->distinct()->orderBy('sales_pic')->pluck('sales_pic'),
            // "Check rates" window (update-51): Rental Rate per model key, End User and Cross Rental Partners, by rental type.
            'mmheProjects' => RentalJob::live()->where('mmhe', true)->whereNotNull('mmhe_project')->groupBy('mmhe_project')->orderByRaw('MAX(start_date) DESC')->pluck('mmhe_project'),
            'rateCard' => Money::can() ? \App\Support\Analysis::rateCard() : [],
        ];
    }
}
