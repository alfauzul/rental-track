<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ListFilters;
use App\Models\InspectionReport;
use App\Models\Machine;
use App\Models\MachineServiceDue;
use App\Models\RentalJob;
use App\Models\ServiceCall;
use App\Models\ServiceTask;
use App\Models\Staff;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Service module, part 1: service calls, workshop tasks, PM due and the past reports. */
class ServiceController extends Controller
{
    use ListFilters;

    public const CALL_TABS = ['open' => 'Open', 'closed' => 'Closed', 'stale' => 'Not closed in Glide', 'all' => 'All'];

    public const TASK_TABS = ['open' => 'Open', 'done' => 'Done'];

    public const DUE_TABS = ['due' => 'Overdue or due in 30 days', 'overdue' => 'Overdue', 'soon' => 'Due in 30 days', 'all' => 'All machines'];

    public const PMA_TABS = ['expired' => 'Expired', 'near' => 'Expiring within 90 days', 'valid' => 'Valid', 'none' => 'No PMA date', 'all' => 'All'];

    /** PM intervals as the Service App records them. */
    public const PM_TYPES = ['First Quarterly / Every 250 Hours', 'Semi-Annually / Every 500 Hours', 'Third Quarterly / Every 750 Hours',
        'Annually / Every 1000 Hours', 'Monthly', 'Daily / Every 8 Hours'];

    /** The general checks on every report (same items as the Service App). */
    public const GENERAL_CHECKS = ['General Items Available', 'Machine walkabout with customer', "Operator's Manual", 'Safety Manual',
        'Placards & Decals', 'Maintenance Record', 'PMA Cert Available', 'Additional Items Available'];

    public function index()
    {
        $today = today();

        return view('service.index', [
            'openCalls' => ServiceCall::live()->open()->count(),
            'newCalls' => ServiceCall::live()->open()->whereNull('attended_at')->count(),
            'openTasks' => ServiceTask::live()->where('done', false)->count(),
            'overdue' => $this->dueQuery()->where('d.overdue', 1)->count(),
            'soon' => $this->dueQuery()->where('d.overdue', 0)->whereBetween('d.next_pm_due', [$today->toDateString(), $today->copy()->addDays(30)->toDateString()])->count(),
            'reports' => InspectionReport::live()->count(),
            'latestCalls' => ServiceCall::live()->open()->with('machine', 'job.client')->latest('reported_at')->limit(5)->get(),
        ]);
    }

    // ---------------------------------------------------------------- Service calls

    public function calls(Request $request)
    {
        $tab = array_key_exists($request->query('tab'), self::CALL_TABS) ? $request->query('tab') : 'open';
        $q = trim((string) $request->query('q'));
        $base = fn () => ServiceCall::live();
        $calls = $base()->with('machine', 'job.client')
            ->when($tab === 'open', fn ($w) => $w->open())
            ->when($tab === 'closed', fn ($w) => $w->where('closed', true))
            ->when($tab === 'stale', fn ($w) => $w->stale())
            ->when($q !== '', function ($w) use ($q) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%';
                $w->where(fn ($s) => $s->where('issue', 'like', $like)->orWhere('service_remarks', 'like', $like)->orWhere('category', 'like', $like)
                    ->orWhereHas('machine', fn ($m) => $m->where('unit_id', 'like', $like)->orWhere('model', 'like', $like))
                    ->orWhereHas('job.client', fn ($c) => $c->where('name', 'like', $like))
                    ->orWhere('service_calls.id', ltrim(preg_replace('/\D/', '', $q), '0') ?: 0));
            })
            ->tap(fn ($w) => $this->applySort($w, $request, [
                'no' => 'service_calls.id', 'reported' => 'service_calls.reported_at',
                'unit' => '(select unit_id from machines where machines.id = service_calls.machine_id)',
                'category' => 'service_calls.category', 'status' => 'service_calls.closed, service_calls.attended_at',
            ], fn ($d) => $d->orderByDesc('reported_at')->orderByDesc('service_calls.id'), 'service_calls.id'))
            ->paginate(30)->withQueryString();

        $counts = [
            'open' => $base()->open()->count(), 'closed' => $base()->where('closed', true)->count(),
            'stale' => $base()->stale()->count(), 'all' => $base()->count(),
        ];

        return view('service.calls', compact('calls', 'tab', 'q', 'counts'));
    }

    public function createCall(Request $request)
    {
        $call = new ServiceCall(['reported_at' => now(), 'reported_by' => $request->user()->name]);
        if ($request->filled('job') && ($job = RentalJob::live()->find($request->integer('job')))) {
            $call->job_id = $job->id;
            $call->machine_id = $job->machine_id;
        } elseif ($request->filled('machine')) {
            $call->machine_id = $request->integer('machine');
        }

        return view('service.call-form', ['call' => $call, ...$this->callLists()]);
    }

    public function storeCall(Request $request)
    {
        $data = $this->validateCall($request);
        $data['reported_by'] = ($data['reported_by'] ?? null) ?: $request->user()->name;
        // The job is the machine's rental on the day reported, when there is one.
        $data['job_id'] = $this->jobFor($data['machine_id'], $data['reported_at']);
        $call = ServiceCall::create($data + ['closed' => false]);

        return redirect()->route('service.calls.show', $call)->with('status', $call->number().' logged.');
    }

    public function showCall(ServiceCall $call)
    {
        abort_if($call->deleted_at, 404);
        $call->load('machine', 'job.client');

        return view('service.call', ['call' => $call, 'staff' => $this->serviceStaff()]);
    }

    public function editCall(ServiceCall $call)
    {
        abort_if($call->deleted_at, 404);

        return view('service.call-form', ['call' => $call, ...$this->callLists()]);
    }

    public function updateCall(Request $request, ServiceCall $call)
    {
        abort_if($call->deleted_at, 404);
        $data = $this->validateCall($request);
        $data['reported_by'] = ($data['reported_by'] ?? null) ?: $call->reported_by;
        $data['job_id'] = $this->jobFor($data['machine_id'], $data['reported_at']) ?? ($data['machine_id'] == $call->machine_id ? $call->job_id : null);
        $call->update($data);

        return redirect()->route('service.calls.show', $call)->with('status', 'Saved.');
    }

    /** Attend: a technician is on it (date/time and who). */
    public function attend(Request $request, ServiceCall $call)
    {
        abort_if($call->deleted_at || $call->closed, 404);
        $data = $request->validate(['attended_at' => ['required', 'date', 'before_or_equal:'.now()->addDay()->toDateTimeString()], 'attended_by' => ['required', 'string', 'max:255']]);
        $call->update($data);

        return redirect()->route('service.calls.show', $call)->with('status', 'Marked attended.');
    }

    /** Close: what was done, the report no., and whether the client is charged (goes to accounts). */
    public function close(Request $request, ServiceCall $call)
    {
        abort_if($call->deleted_at || $call->closed, 404);
        $data = $request->validate([
            'closed_at' => ['required', 'date'],
            'service_remarks' => ['required', 'string', 'max:5000'],
            'service_report_no' => ['nullable', 'string', 'max:60'],
            'chargeable' => ['required', 'boolean'],
            'amount_to_charge' => ['nullable', 'required_if:chargeable,1', 'numeric', 'min:0', 'max:9999999'],
            'remarks_to_accounts' => ['nullable', 'string', 'max:2000'],
        ], ['amount_to_charge.required_if' => 'Enter the amount to charge the client.', 'service_remarks.required' => 'Say what was done.']);
        if (! $request->boolean('chargeable')) {
            $data['amount_to_charge'] = null;
        }
        $call->update($data + ['closed' => true, 'closed_by' => $request->user()->name,
            'attended_at' => $call->attended_at ?? $data['closed_at'], 'attended_by' => $call->attended_by ?? $request->user()->name]);

        return redirect()->route('service.calls.show', $call)->with('status', $call->number().' closed.');
    }

    public function reopen(Request $request, ServiceCall $call)
    {
        abort_if($call->deleted_at || ! $call->closed, 404);
        $call->update(['closed' => false, 'closed_at' => null, 'closed_by' => null]);

        return redirect()->route('service.calls.show', $call)->with('status', 'Reopened.');
    }

    private function validateCall(Request $request): array
    {
        return $request->validate([
            'machine_id' => ['required', 'integer', Rule::exists('machines', 'id')],
            'reported_at' => ['required', 'date'],
            'reported_by' => ['nullable', 'string', 'max:255'],
            'issue' => ['required', 'string', 'max:5000'],
            'category' => ['nullable', 'string', 'max:255'],
            'machine_hours' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'assigned_to' => ['nullable', 'string', 'max:255'],
            'in_house' => ['nullable', 'boolean'],
        ], ['issue.required' => 'Describe the problem.']) + ['in_house' => $request->boolean('in_house')];
    }

    private function jobFor(int $machineId, $at): ?int
    {
        $day = \Carbon\Carbon::parse($at)->toDateString();

        return RentalJob::live()->where('machine_id', $machineId)->where('status', 'confirmed')
            ->where('start_date', '<=', $day)->where('end_date', '>=', $day)->orderByDesc('start_date')->value('id');
    }

    private function callLists(): array
    {
        return [
            'machines' => Machine::orderBy('unit_id')->get(['id', 'unit_id', 'model', 'hidden']),
            'categories' => collect(ServiceCall::CATEGORIES)->merge(ServiceCall::whereNotNull('category')->distinct()->pluck('category'))->unique()->values(),
            'staff' => $this->serviceStaff(),
        ];
    }

    private function serviceStaff()
    {
        return Staff::where('active', true)->whereIn('role', ['service', 'admin'])->orderBy('name')->pluck('name');
    }

    // ---------------------------------------------------------------- Workshop tasks

    public function tasks(Request $request)
    {
        $tab = array_key_exists($request->query('tab'), self::TASK_TABS) ? $request->query('tab') : 'open';
        $q = trim((string) $request->query('q'));
        $tasks = ServiceTask::live()->with('machine', 'job.client')->where('done', $tab === 'done')
            ->when($q !== '', function ($w) use ($q) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%';
                $w->where(fn ($s) => $s->where('item', 'like', $like)->orWhere('description', 'like', $like)
                    ->orWhereHas('machine', fn ($m) => $m->where('unit_id', 'like', $like)));
            })
            ->orderBy($tab === 'done' ? 'done_at' : 'added_at', 'desc')->paginate(30)->withQueryString();
        $counts = ['open' => ServiceTask::live()->where('done', false)->count(), 'done' => ServiceTask::live()->where('done', true)->count()];

        return view('service.tasks', compact('tasks', 'tab', 'q', 'counts') + ['machines' => Machine::rentable()->orderBy('unit_id')->get(['id', 'unit_id', 'model'])]);
    }

    public function storeTask(Request $request)
    {
        $data = $request->validate([
            'machine_id' => ['required', 'integer', Rule::exists('machines', 'id')],
            'item' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'target_date' => ['nullable', 'date'],
        ]);
        ServiceTask::create($data + ['done' => false, 'added_by' => $request->user()->name, 'added_at' => now(),
            'job_id' => $this->jobFor($data['machine_id'], now())]);

        return back()->with('status', 'Task added. The machine shows as In service until the task is done.');
    }

    public function doneTask(Request $request, ServiceTask $task)
    {
        abort_if($task->deleted_at, 404);
        $done = ! $task->done;
        $task->update(['done' => $done, 'done_by' => $done ? $request->user()->name : null, 'done_at' => $done ? now() : null]);

        return back()->with('status', $done ? 'Task done.' : 'Task reopened.');
    }

    // ---------------------------------------------------------------- PM due

    private function dueQuery()
    {
        return DB::table('machine_service_due as d')->join('machines as m', 'm.id', '=', 'd.machine_id')
            ->where('m.hidden', false)->where('m.ownership', 'own_fleet');
    }

    public function due(Request $request)
    {
        $tab = array_key_exists($request->query('tab'), self::DUE_TABS) ? $request->query('tab') : 'due';
        $today = today()->toDateString();
        $soonEnd = today()->addDays(30)->toDateString();
        $q = trim((string) $request->query('q'));
        $rows = $this->dueQuery()
            ->select('d.*', 'm.model', 'm.machine_type', 'm.current_hourmeter')
            ->when($tab === 'overdue', fn ($w) => $w->where('d.overdue', 1))
            ->when($tab === 'due', fn ($w) => $w->where(fn ($x) => $x->where('d.overdue', 1)->orWhere('d.next_pm_due', '<=', $soonEnd)))
            ->when($tab === 'soon', fn ($w) => $w->where('d.overdue', 0)->whereBetween('d.next_pm_due', [$today, $soonEnd]))
            ->when($q !== '', fn ($w) => $w->where(fn ($s) => $s->where('d.unit_id', 'like', '%'.$q.'%')->orWhere('m.model', 'like', '%'.$q.'%')))
            ->orderByRaw('d.next_pm_due is null, d.next_pm_due')->orderBy('d.unit_id')->get();
        $counts = [
            'due' => $this->dueQuery()->where(fn ($x) => $x->where('d.overdue', 1)->orWhere('d.next_pm_due', '<=', $soonEnd))->count(),
            'overdue' => $this->dueQuery()->where('d.overdue', 1)->count(),
            'soon' => $this->dueQuery()->where('d.overdue', 0)->whereBetween('d.next_pm_due', [$today, $soonEnd])->count(),
            'all' => $this->dueQuery()->count(),
        ];
        // Current job per machine, for the "on rent" column.
        $jobs = RentalJob::live()->with('client')->where('status', 'confirmed')->where('start_date', '<=', $today)->where('end_date', '>=', $today)
            ->whereIn('machine_id', $rows->pluck('machine_id'))->get()->keyBy('machine_id');

        return view('service.due', compact('rows', 'tab', 'counts', 'jobs', 'q'));
    }

    // ---------------------------------------------------------------- Reports

    public function reports(Request $request)
    {
        $kind = array_key_exists($request->query('kind'), InspectionReport::KINDS) ? $request->query('kind') : 'pm';
        $f = $this->filterValues($request);
        $reports = InspectionReport::live()->with('machine')
            ->when($kind, fn ($w) => $w->where('kind', $kind))
            ->when($request->query('type') === 'boom_lift' || $request->query('type') === 'scissor_lift', fn ($w) => $w->where('machine_type', $request->query('type')))
            ->tap(fn ($w) => $this->applyFilters($w, ['q' => ''] + $f, 'date(report_date)', [], 'customer'))
            ->when($f['q'] !== '', function ($w) use ($f) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $f['q']).'%';
                $w->where(fn ($s) => $s->where('report_no', 'like', $like)->orWhere('customer', 'like', $like)->orWhere('site_location', 'like', $like)
                    ->orWhere('inspected_by_name', 'like', $like)->orWhereHas('machine', fn ($m) => $m->where('unit_id', 'like', $like)));
            })
            ->tap(fn ($w) => $this->applySort($w, $request, ['no' => 'report_no', 'date' => 'report_date', 'kind' => 'kind', 'hours' => 'hourmeter',
                'unit' => '(select unit_id from machines where machines.id = inspection_reports.machine_id)'],
                fn ($d) => $d->orderByDesc('report_date')->orderByDesc('id'), 'inspection_reports.id'))
            ->paginate($f['per'])->withQueryString();
        $counts = InspectionReport::live()->select('kind', DB::raw('count(*) n'))->groupBy('kind')->pluck('n', 'kind');

        return view('service.reports', compact('reports', 'kind', 'counts', 'f'));
    }

    public function showReport(InspectionReport $report)
    {
        abort_if($report->deleted_at, 404);
        $report->load('machine', 'job.client', 'photos');

        return view('service.report', ['report' => $report, 'parts' => $report->parts()]);
    }

    // ---------------------------------------------------------------- PMA

    public function pma(Request $request)
    {
        $tab = array_key_exists($request->query('tab'), self::PMA_TABS) ? $request->query('tab') : 'expired';
        $owner = \App\Support\Availability::owner($request->query('owner'));
        $q = trim((string) $request->query('q'));
        $today = today()->toDateString();
        $near = today()->addDays(Machine::PMA_NEAR_DAYS)->toDateString();
        $base = fn () => Machine::rentable()->where('ownership', $owner);
        $apply = fn ($w, $t) => match ($t) {
            'expired' => $w->where('pma_expiry', '<', $today),
            'near' => $w->whereBetween('pma_expiry', [$today, $near]),
            'valid' => $w->where('pma_expiry', '>', $near),
            'none' => $w->whereNull('pma_expiry'),
            default => $w,
        };
        $machines = $apply($base(), $tab)
            ->when($q !== '', fn ($w) => $w->where(fn ($s) => $s->where('unit_id', 'like', "%$q%")->orWhere('model', 'like', "%$q%")->orWhere('pma_no', 'like', "%$q%")))
            ->orderByRaw('pma_expiry is null, pma_expiry')->orderBy('unit_id')->get();
        $counts = collect(array_keys(self::PMA_TABS))->mapWithKeys(fn ($t) => [$t => $apply($base(), $t)->count()]);

        return view('service.pma', compact('machines', 'tab', 'counts', 'owner', 'q'));
    }

    // ---------------------------------------------------------------- New service job (+PM)

    public function chooser()
    {
        return view('service.new');
    }

    public function createReport(Request $request)
    {
        $kind = array_key_exists($request->query('kind'), InspectionReport::KINDS) ? $request->query('kind') : 'pm';
        $report = new InspectionReport(['kind' => $kind, 'report_date' => now(), 'inspected_by_name' => $request->user()->name,
            'machine_id' => $request->integer('machine') ?: null, 'mob_demob' => ['pdi' => 'Mob', 'receiving' => 'Demob'][$kind] ?? null]);

        return view('service.report-form', ['report' => $report, 'machines' => Machine::orderBy('unit_id')->get(['id', 'unit_id', 'model', 'machine_type', 'current_hourmeter', 'hidden']),
            'staff' => $this->serviceStaff(), 'jobs' => $this->currentJobs()]);
    }

    public function storeReport(Request $request)
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(InspectionReport::KINDS))],
            'machine_id' => ['required', 'integer', Rule::exists('machines', 'id')],
            'report_date' => ['required', 'date'],
            'hourmeter' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'inspection_type' => ['nullable', 'string', 'max:255'],
            'customer' => ['nullable', 'string', 'max:255'],
            'site_location' => ['nullable', 'string', 'max:255'],
            'mob_demob' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', Rule::in(['Claimable', 'Non-Claimable'])],
            'checks' => ['nullable', 'array'],
            'checks.*' => ['nullable', Rule::in(['Yes', 'No', 'N/A'])],
            'remarks' => ['nullable', 'string', 'max:5000'],
            'parts' => ['nullable', 'string', 'max:5000'],
            'inspected_by_name' => ['required', 'string', 'max:255'],
            'checked_by_name' => ['nullable', 'string', 'max:255'],
        ], ['inspection_type.required' => 'Pick the PM interval.']);
        if ($data['kind'] === 'pm' && blank($data['inspection_type'] ?? null)) {
            return back()->withInput()->withErrors(['inspection_type' => 'Pick the PM interval.']);
        }
        $machine = Machine::find($data['machine_id']);
        $checks = collect(self::GENERAL_CHECKS)->mapWithKeys(fn ($c, $i) => [$c => $request->input("checks.$i")])->filter()->all();

        $report = DB::transaction(function () use ($data, $machine, $checks, $request) {
            $prefix = $machine->machine_type === 'boom_lift' ? 'PM-B-' : ($machine->machine_type === 'scissor_lift' ? 'PM-S-' : 'PM-O-');
            $last = InspectionReport::where('report_no', 'like', $prefix.'%')->lockForUpdate()
                ->selectRaw('max(cast(substring(report_no, ?) as unsigned)) n', [strlen($prefix) + 1])->value('n');
            $report = InspectionReport::create([
                'report_no' => $prefix.str_pad((string) ((int) $last + 1), 4, '0', STR_PAD_LEFT),
                'machine_id' => $machine->id, 'machine_type' => in_array($machine->machine_type, ['boom_lift', 'scissor_lift'], true) ? $machine->machine_type : 'other',
                'job_id' => $this->jobFor($machine->id, $data['report_date']),
                'kind' => $data['kind'], 'inspection_type' => $data['inspection_type'] ?? null, 'report_date' => $data['report_date'],
                'hourmeter' => $data['hourmeter'] ?? null, 'customer' => $data['customer'] ?? null, 'site_location' => $data['site_location'] ?? null,
                'mob_demob' => $data['mob_demob'] ?? null, 'category' => $data['category'] ?? null, 'general_checks' => $checks ?: null,
                'remarks' => $data['remarks'] ?? null, 'inspected_by_name' => $data['inspected_by_name'], 'inspected_by_email' => $request->user()->email,
                'checked_by_name' => $data['checked_by_name'] ?? null,
            ]);
            foreach (array_filter(array_map('trim', preg_split('/\R/', (string) ($data['parts'] ?? '')))) as $part) {
                DB::table('parts_replaced')->insert(['report_id' => $report->id, 'part_name' => mb_substr($part, 0, 255)]);
            }
            // A higher hourmeter reading updates the machine.
            if (($data['hourmeter'] ?? null) !== null && (float) $data['hourmeter'] > (float) $machine->current_hourmeter) {
                $machine->update(['current_hourmeter' => $data['hourmeter']]);
            }

            return $report;
        });

        return redirect()->route('service.reports.show', $report)->with('status', $report->report_no.' saved.');
    }

    /** machine id => [client, site] of its rental today, to prefill the report. */
    private function currentJobs(): array
    {
        return RentalJob::live()->with('client')->where('status', 'confirmed')->where('start_date', '<=', today())->where('end_date', '>=', today())->get()
            ->mapWithKeys(fn ($j) => [$j->machine_id => ['customer' => $j->client->name ?? '', 'site' => $j->site_name ?? '']])->all();
    }
}
