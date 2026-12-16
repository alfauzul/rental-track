<?php

namespace App\Http\Controllers;

use App\Billing\Billing;
use App\Models\Client;
use App\Models\JobRemark;
use App\Models\Machine;
use App\Models\MachineServiceDue;
use App\Models\Movement;
use App\Models\RentalJob;
use App\Support\Access;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RentalController extends Controller
{
    public const TABS = ['on_rent' => 'On rent', 'upcoming' => 'Upcoming', 'ended' => 'Ended', 'tentative' => 'Tentative'];

    public function index(Request $request)
    {
        $tab = array_key_exists($request->query('tab'), self::TABS) ? $request->query('tab') : 'on_rent';
        $q = trim((string) $request->query('q'));
        $today = today()->toDateString();

        $jobs = RentalJob::live()->with(['machine.serviceDue', 'client'])
            ->when($tab === 'on_rent', fn ($w) => $w->where('status', 'confirmed')->where('start_date', '<=', $today)->where('end_date', '>=', $today)->orderBy('end_date'))
            ->when($tab === 'upcoming', fn ($w) => $w->where('status', 'confirmed')->where('start_date', '>', $today)->orderBy('start_date'))
            ->when($tab === 'ended', fn ($w) => $w->where('status', 'confirmed')->where('end_date', '<', $today)->orderByDesc('end_date'))
            ->when($tab === 'tentative', fn ($w) => $w->where('status', 'tentative')->orderBy('start_date'))
            ->when($q !== '', function ($w) use ($q) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%';
                $w->where(fn ($s) => $s->where('site_name', 'like', $like)
                    ->orWhereHas('machine', fn ($m) => $m->where('unit_id', 'like', $like)->orWhere('model', 'like', $like))
                    ->orWhereHas('client', fn ($c) => $c->where('name', 'like', $like))
                    ->orWhere('id', ltrim(preg_replace('/\D/', '', $q), '0') ?: 0));
            })
            ->paginate(30)->withQueryString();

        $counts = [
            'on_rent' => RentalJob::live()->where('status', 'confirmed')->where('start_date', '<=', $today)->where('end_date', '>=', $today)->count(),
            'upcoming' => RentalJob::live()->where('status', 'confirmed')->where('start_date', '>', $today)->count(),
            'tentative' => RentalJob::live()->where('status', 'tentative')->count(),
        ];

        return view('rental.index', compact('jobs', 'tab', 'q', 'counts'));
    }

    public function show(Request $request, RentalJob $job)
    {
        abort_if($job->deleted_at, 404);
        $job->load(['machine.serviceDue', 'client', 'movements.driver', 'movements.vehicle', 'remarksLog']);
        $lines = Access::allows($request->user(), 'accounts') ? $job->invoiceLines()->get() : null;

        return view('rental.show', compact('job', 'lines'));
    }

    public function create()
    {
        return view('rental.form', ['job' => new RentalJob(['status' => 'confirmed', 'rental_type' => 'monthly', 'transport' => 'delivery', 'start_date' => today()]), ...$this->formLists()]);
    }

    public function edit(RentalJob $job)
    {
        abort_if($job->deleted_at, 404);

        return view('rental.form', ['job' => $job->load('client', 'machine'), ...$this->formLists()]);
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

    private function save(Request $request, RentalJob $job)
    {
        $data = $request->validate([
            'client_name' => ['required', 'string', 'max:255'],
            'machine_id' => ['required', 'integer', Rule::exists('machines', 'id')],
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
            'site_pic_name' => ['nullable', 'string', 'max:255'],
            'site_pic_phone' => ['nullable', 'string', 'max:255'],
            'sales_pic' => ['nullable', 'string', 'max:255'],
            'remarks' => ['nullable', 'string', 'max:5000'],
        ], ['end_date.after_or_equal' => 'The end date cannot be before the start date.']);

        $machineChanged = (int) $job->machine_id !== (int) $data['machine_id'];
        if ($machineChanged && $data['status'] !== 'cancelled') {
            $due = MachineServiceDue::find($data['machine_id']);
            if ($due?->overdue) {
                throw ValidationException::withMessages(['machine_id' => 'This machine is overdue for service (due '.$due->next_pm_due->format('j M Y').') and cannot be booked until it is serviced.']);
            }
        }
        if ($data['status'] === 'confirmed') {
            $clash = RentalJob::live()->with('client')->where('machine_id', $data['machine_id'])->where('status', 'confirmed')
                ->where('id', '!=', $job->id ?? 0)
                ->where('start_date', '<=', $data['end_date'])->where('end_date', '>=', $data['start_date'])->first();
            if ($clash) {
                throw ValidationException::withMessages(['machine_id' => 'This machine is already booked from '.$clash->start_date->format('j M').' to '.$clash->end_date->format('j M Y').' ('.($clash->client->name ?? 'another job').', '.$clash->number().').']);
            }
        }

        $client = Client::live()->where('name', trim($data['client_name']))->first()
            ?? Client::create(['name' => trim($data['client_name']), 'sales_pic' => $data['sales_pic'] ?? null]);
        unset($data['client_name']);
        $data['client_id'] = $client->id;
        $data['mob_date'] ??= $data['start_date'];
        $data['demob_date'] ??= $data['end_date'];
        $data['transport_charge'] ??= 0;
        $data['updated_by'] = $request->user()->name;

        try {
            DB::transaction(function () use ($job, $data) {
                $job->fill($data)->save();
                $this->syncMovements($job);
                Billing::sync($job->fresh(['machine', 'client']));
            });
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'overdue for service')) {
                throw ValidationException::withMessages(['machine_id' => 'This machine is overdue for service and cannot be booked until it is serviced.']);
            }
            throw $e;
        }

        return redirect()->route('rental.show', $job)->with('status', $job->wasRecentlyCreated ? 'Rental job created.' : 'Rental job saved.');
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
        ];
    }
}
