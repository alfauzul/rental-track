<?php

namespace App\Http\Controllers;

use App\Hr\AutoEntries;
use App\Support\Access;
use App\Support\Money;
use App\Support\Notify;
use App\Support\ReadyRules;
use App\Http\Controllers\Concerns\KeepsPhotos;
use App\Http\Controllers\Concerns\ListFilters;
use App\Models\InspectionReport;
use App\Models\Machine;
use App\Models\MachineServiceDue;
use App\Models\Photo;
use App\Models\RentalJob;
use App\Models\ServiceCall;
use App\Models\ServiceTask;
use App\Models\ServiceTaskUpdate;
use App\Models\ServiceVisit;
use App\Support\GoogleDrive;
use App\Models\Staff;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Throwable;

/** Service module, part 1: service calls, workshop tasks, PM due and the past reports. */
class ServiceController extends Controller
{
    use KeepsPhotos, ListFilters;

    /** Session list of the calls this person logged since signing in. */
    private const LOGGED = 'logged_calls';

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
            'overdue' => self::dueQuery()->where('d.overdue', 1)->count(),
            'soon' => self::dueQuery()->where('d.overdue', 0)->whereBetween('d.next_pm_due', [$today->toDateString(), $today->copy()->addDays(30)->toDateString()])->count(),
            'reports' => InspectionReport::live()->count(),
            'waiting' => self::waiting(),
            'latestCalls' => ServiceCall::live()->open()->with('machine', 'job.client')->latest('reported_at')->limit(5)->get(),
        ]);
    }

    // ---------------------------------------------------------------- Service calls

    public function calls(Request $request)
    {
        $tab = array_key_exists($request->query('tab'), self::CALL_TABS) ? $request->query('tab') : 'open';
        $q = trim((string) $request->query('q'));
        $base = fn () => ServiceCall::live();
        $calls = $base()->with('machine', 'job.client')->withCount('visits')
            ->when($tab === 'open', fn ($w) => $w->open())
            ->when($tab === 'closed', fn ($w) => $w->where('closed', true))
            ->when($tab === 'stale', fn ($w) => $w->stale())
            ->when($q !== '', function ($w) use ($q) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%';
                $w->where(fn ($s) => $s->where('issue', 'like', $like)->orWhere('service_remarks', 'like', $like)->orWhere('category', 'like', $like)
                    ->orWhereHas('visits', fn ($v) => $v->where('work_done', 'like', $like)->orWhere('attended_by', 'like', $like))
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

        return view('service.call-form', ['call' => $call, ...$this->callLists($call)]);
    }

    public function storeCall(Request $request)
    {
        $data = $this->validateCall($request);
        $data['reported_by'] = ($data['reported_by'] ?? null) ?: $request->user()->name;
        // The job is the machine's rental on the day reported, when there is one.
        $data['job_id'] = $this->jobFor($data['machine_id'], $data['reported_at']);
        $call = ServiceCall::create($data + ['closed' => false]);
        $call->load('machine', 'job.client');
        Notify::send('service_call_new', 'Service call '.$call->number().' for '.($call->machine->unit_id ?? 'a machine').' created by '.$request->user()->name,
            self::callSummary($call), route('service.calls.show', $call), $request->user());

        // Whoever logs a call can add photos of the problem to it, also without Service Edit, until they sign out (update-135).
        $request->session()->push(self::LOGGED, $call->id);
        // Without Service access the call itself stays closed: go to the job or machine it is about.
        [$page, $record] = match (true) {
            Access::opens($request->user(), 'service.calls.show') => ['service.calls.show', $call],
            $call->job !== null && Access::opens($request->user(), 'rental.show') => ['rental.show', $call->job],
            Access::opens($request->user(), 'fleet.show') => ['fleet.show', $call->machine],
            default => ['service.calls.create', []],
        };

        return redirect()->route($page, $record)->with('status', $call->number().' logged. '
            .($page === 'service.calls.show' ? 'You can add photos of the problem below.' : 'The service team can see it now.'));
    }

    /** Photos: Service Edit, or the "before" photos of an open call this person just logged. */
    private function canPhoto(Request $request, ServiceCall $call, string $slot): bool
    {
        return Access::allows($request->user(), 'service', 'edit')
            || ($slot === 'before' && ! $call->closed && in_array($call->id, $request->session()->get(self::LOGGED, []), true));
    }

    public function showCall(Request $request, ServiceCall $call)
    {
        abort_if($call->deleted_at, 404);
        $call->load('machine', 'job.client', 'photos', 'visits');

        return view('service.call', ['call' => $call, 'team' => Staff::serviceTeam($call->visits->pluck('helpers')->flatten()->filter()->all()), 'drive' => GoogleDrive::connected(),
            'photoSlots' => array_values(array_filter(array_keys(ServiceCall::PHOTO_SLOTS), fn ($s) => $this->canPhoto($request, $call, $s)))]);
    }

    public function editCall(ServiceCall $call)
    {
        abort_if($call->deleted_at, 404);

        return view('service.call-form', ['call' => $call, ...$this->callLists($call)]);
    }

    public function updateCall(Request $request, ServiceCall $call)
    {
        abort_if($call->deleted_at, 404);
        $data = $this->validateCall($request, $call);
        $data['issue'] = Money::restore($data['issue'], $call->issue, 'issue');
        $data['reported_by'] = ($data['reported_by'] ?? null) ?: $call->reported_by;
        $data['job_id'] = $this->jobFor($data['machine_id'], $data['reported_at']) ?? ($data['machine_id'] == $call->machine_id ? $call->job_id : null);
        $call->update($data);
        // The machine and call details also show on the visits' timesheet activities.
        $call->visits->each(fn ($v) => AutoEntries::visit($v));

        return redirect()->route('service.calls.show', $call)->with('status', 'Saved.');
    }

    /** A visit to the call: when, who went, who helped and what was done. As many as it takes until the issue is fixed. */
    public function storeVisit(Request $request, ServiceCall $call)
    {
        abort_if($call->deleted_at || $call->closed, 404);
        $data = $this->validateVisit($request);
        // The same visit sent twice (a double tap) counts once.
        $same = $call->visits()->where('visited_at', $data['visited_at'])->where('attended_by', $data['attended_by'])->first();

        $note = $this->saveVisit($request, $same ?? $call->visits()->make(), $data);
        $call->syncAttended();

        return $this->visitSaved($call, 'Visit saved.', $note);
    }

    public function updateVisit(Request $request, ServiceCall $call, ServiceVisit $visit)
    {
        $this->openVisit($call, $visit);

        $note = $this->saveVisit($request, $visit, $this->validateVisit($request));
        $call->syncAttended();

        return $this->visitSaved($call, 'Visit saved.', $note);
    }

    public function destroyVisit(ServiceCall $call, ServiceVisit $visit)
    {
        $this->openVisit($call, $visit);
        $visit->update(['deleted_at' => now()]);
        $call->syncAttended();
        AutoEntries::visit($visit);

        return $this->visitSaved($call, 'Visit removed.');
    }

    private function openVisit(ServiceCall $call, ServiceVisit $visit): void
    {
        abort_if($call->deleted_at || $call->closed || $visit->deleted_at || (int) $visit->call_id !== (int) $call->id, 404);
    }

    private function visitSaved(ServiceCall $call, string $done, string $note = '')
    {
        return redirect()->route('service.calls.show', $call)->with('status', trim($done.' '.$note));
    }

    private function validateVisit(Request $request, string $what = 'A visit'): array
    {
        $data = $request->validate([
            'visited_at' => ['required', 'date', 'before_or_equal:'.now()->endOfDay()->toDateTimeString()],
            'attended_by' => ['required', 'string', 'max:255'],
            'work_done' => ['nullable', 'string', 'max:5000'],
            ...self::helperRules(),
        ], ['visited_at.before_or_equal' => $what.' cannot be in the future.']);
        $data['visited_at'] = \Carbon\Carbon::parse($data['visited_at'])->toDateTimeString();

        return $data;
    }

    /** Saves the visit (to a call or a workshop task) and puts it on the timesheets; returns the sentence about the timesheets. */
    private function saveVisit(Request $request, ServiceVisit $visit, array $data): string
    {
        $visit->fill(['visited_at' => $data['visited_at'], 'attended_by' => $data['attended_by'], 'work_done' => Money::restore($data['work_done'] ?? null, $visit->work_done, 'work_done'),
            'helpers' => self::helperIds($request) ?: null]);
        $visit->fill($visit->exists ? ['updated_at' => now()] : ['created_by' => $request->user()->name, 'created_at' => now()])->save();

        return AutoEntries::visit($visit);
    }

    public static function helperRules(): array
    {
        return ['helpers' => ['nullable', 'array', 'max:30'], 'helpers.*' => ['integer', Rule::exists('staff', 'id')]];
    }

    /** @return list<int> the ticked "who helped" people */
    public static function helperIds(Request $request): array
    {
        return array_values(array_unique(array_map('intval', (array) $request->input('helpers', []))));
    }

    /** Close: what was done, the report no., and whether the client is charged (goes to accounts). */
    public function close(Request $request, ServiceCall $call)
    {
        abort_if($call->deleted_at || $call->closed, 404);
        $data = $request->validate([
            'closed_at' => ['required', 'date'],
            'service_remarks' => ['required', 'string', 'max:5000'],
            'service_report_no' => ['nullable', 'string', 'max:60'],
            // Nobody has recorded a visit: closing records it, unless the issue was solved without one.
            'visited' => ['nullable', 'boolean'],
            'attended_by' => [Rule::requiredIf($request->boolean('visited') && $call->visits()->doesntExist()), 'nullable', 'string', 'max:255'],
            ...self::helperRules(),
            'chargeable' => ['required', 'boolean'],
            'amount_to_charge' => ['nullable', 'required_if:chargeable,1', 'numeric', 'min:0', 'max:9999999'],
            'remarks_to_accounts' => ['nullable', 'string', 'max:2000'],
        ], ['amount_to_charge.required_if' => 'Enter the amount to charge the client.', 'service_remarks.required' => 'Say what was done.']);
        $data['service_remarks'] = Money::restore($data['service_remarks'], $call->workText(), 'service_remarks');
        if (! $request->boolean('chargeable')) {
            $data['amount_to_charge'] = null;
        }
        $visit = '';
        if ($request->boolean('visited', true) && $call->visits()->doesntExist()) {
            $visit = $this->saveVisit($request, $call->visits()->make(), ['visited_at' => $data['closed_at'], 'work_done' => $data['service_remarks'],
                'attended_by' => $data['attended_by'] ?? $request->user()->name]);
            $call->syncAttended();
        }
        $call->update(\Illuminate\Support\Arr::except($data, ['visited', 'attended_by', 'helpers']) + ['closed' => true, 'closed_by' => $request->user()->name]);

        $call->load('machine', 'job.client');
        Notify::send('service_call_closed', 'Service call '.$call->number().' for '.($call->machine->unit_id ?? 'a machine').' has been closed by '.$request->user()->name,
            mb_strimwidth((string) $call->service_remarks, 0, 160, '…'), route('service.calls.show', $call), $request->user());

        return redirect()->route('service.calls.show', $call)->with('status', trim($call->number().' closed. '.$visit));
    }

    public function reopen(Request $request, ServiceCall $call)
    {
        abort_if($call->deleted_at || ! $call->closed, 404);
        $call->update(['closed' => false, 'closed_at' => null, 'closed_by' => null]);

        return redirect()->route('service.calls.show', $call)->with('status', 'Reopened.');
    }

    /** A photo from before or after the repair. Still possible once the call is closed, as photos often come in later. */
    public function addCallPhoto(Request $request, ServiceCall $call)
    {
        abort_if($call->deleted_at, 404);
        $data = $this->validatePhoto($request, ['slot' => ['required', Rule::in(array_keys(ServiceCall::PHOTO_SLOTS))]]);
        abort_unless($this->canPhoto($request, $call, $data['slot']), 403);
        if ($call->photos()->where('slot', $data['slot'])->count() >= ServiceCall::MAX_PHOTOS) {
            return response()->json(['message' => 'Up to '.ServiceCall::MAX_PHOTOS.' photos each for before and after. Remove one first.'], 422);
        }
        $id = $this->photoToDrive($request, $call->number().' - '.$data['slot'],
            fn () => GoogleDrive::folder('Service calls', GoogleDrive::machineFolder($call->machine->unit_id ?? 'No machine')));
        if (! is_string($id)) {
            return $id;
        }
        $photo = Photo::create(['service_call_id' => $call->id, 'slot' => $data['slot'], 'drive_file_id' => $id]);

        return response()->json(['id' => $photo->id, 'url' => $photo->url(), 'delete' => route('service.calls.photos.destroy', [$call, $photo])]);
    }

    /** Open calls only: a closed call keeps its photos (reopen it to remove one). */
    public function deleteCallPhoto(Request $request, ServiceCall $call, Photo $photo)
    {
        abort_if($call->deleted_at || (int) $photo->service_call_id !== (int) $call->id, 404);
        abort_if($call->closed || ! $this->canPhoto($request, $call, (string) $photo->slot), 403);
        $this->dropPhoto($photo);

        return response()->json(['ok' => true]);
    }

    private function validateCall(Request $request, ?ServiceCall $call = null): array
    {
        return $request->validate([
            'machine_id' => ['required', 'integer', Machine::existsRule($call?->machine_id)],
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

    private function callLists(?ServiceCall $call = null): array
    {
        return [
            // A call on a machine deleted since keeps it.
            'machines' => Machine::withTrashed()->where(fn ($q) => $q->whereNull('deleted_at')->when($call?->machine_id, fn ($w, $id) => $w->orWhere('id', $id)))
                ->orderBy('unit_id')->get(['id', 'unit_id', 'model', 'hidden']),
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
        $machine = (int) $request->query('machine') ?: null;
        $filtered = fn ($w) => $w
            ->when($machine, fn ($w) => $w->where('service_tasks.machine_id', $machine))
            ->when($q !== '', function ($w) use ($q) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%';
                $w->where(fn ($s) => $s->where('item', 'like', $like)->orWhere('description', 'like', $like)
                    ->orWhereHas('machine', fn ($m) => $m->where('unit_id', 'like', $like)->orWhere('model', 'like', $like)));
            });
        $tasks = ServiceTask::live()->with('machine', 'job.client', 'latestUpdate')->withCount('updates', 'visits')->withMax('visits', 'visited_at')->where('done', $tab === 'done')
            ->tap($filtered)
            ->tap(fn ($w) => $this->applySort($w, $request, [
                'unit' => '(select unit_id from machines where machines.id = service_tasks.machine_id)',
                'task' => 'service_tasks.item',
                'job' => '(select id from rental_jobs where rental_jobs.id = service_tasks.job_id)',
                'added' => 'service_tasks.added_at',
                'target' => $tab === 'done' ? 'service_tasks.done_at' : 'service_tasks.target_date',
            ], fn ($d) => $d->orderByDesc($tab === 'done' ? 'done_at' : 'added_at')->orderByDesc('service_tasks.id'), 'service_tasks.id'))
            ->paginate(30)->withQueryString();
        $counts = [
            'open' => ServiceTask::live()->where('done', false)->tap($filtered)->count(),
            'done' => ServiceTask::live()->where('done', true)->tap($filtered)->count(),
        ];
        // Machines that have tasks, for the machine filter.
        $machines = Machine::withTrashed()->whereIn('id', ServiceTask::live()->whereNotNull('machine_id')->select('machine_id'))
            ->orderBy('unit_id')->get(['id', 'unit_id', 'model']);

        return view('service.tasks', compact('tasks', 'tab', 'q', 'machine', 'counts', 'machines'));
    }

    public function createTask(Request $request)
    {
        return view('service.task-form', ['machines' => Machine::rentable()->orderBy('unit_id')->get(['id', 'unit_id', 'model'])]);
    }

    public function storeTask(Request $request)
    {
        $data = $request->validate([
            'machine_id' => ['required', 'integer', Machine::existsRule()],
            'item' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'target_date' => ['nullable', 'date'],
        ]);
        $task = ServiceTask::create($data + ['done' => false, 'added_by' => $request->user()->name, 'added_at' => now(),
            'job_id' => $this->jobFor($data['machine_id'], now())]);

        return redirect()->route('service.tasks.show', $task)
            ->with('status', 'Task added. '.(ReadyRules::on('task') ? 'The machine shows as In service until the task is done. ' : '').'Add updates below as the work goes on.');
    }

    public function showTask(ServiceTask $task)
    {
        abort_if($task->deleted_at, 404);
        $task->load('machine', 'job.client', 'updates', 'visits');

        return view('service.task', ['task' => $task, 'team' => Staff::serviceTeam($task->visits->pluck('helpers')->flatten()->filter()->all()), 'drive' => GoogleDrive::connected(),
            'machines' => Machine::rentable()->orderBy('unit_id')->get(['id', 'unit_id', 'model'])]);
    }

    public function updateTask(Request $request, ServiceTask $task)
    {
        abort_if($task->deleted_at, 404);
        $data = $request->validate([
            'machine_id' => ['required', 'integer', Machine::existsRule($task->machine_id)],
            'item' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'target_date' => ['nullable', 'date'],
        ]);
        if ((int) $data['machine_id'] !== (int) $task->machine_id) {
            $data['job_id'] = $this->jobFor($data['machine_id'], $task->added_at ?? now());
        }
        $task->update($data);
        // The machine and the task's name also show on the attendances' timesheet activities.
        $task->visits->each(fn ($v) => AutoEntries::visit($v));

        return redirect()->route('service.tasks.show', $task)->with('status', 'Task saved.');
    }

    /** An attendance: someone worked on the task. As many as it takes until the task is marked done (zul 24 Dec). */
    public function storeTaskVisit(Request $request, ServiceTask $task)
    {
        abort_if($task->deleted_at || $task->done, 404);
        $data = $this->validateVisit($request, 'An attendance');
        // The same attendance sent twice (a double tap) counts once.
        $same = $task->visits()->where('visited_at', $data['visited_at'])->where('attended_by', $data['attended_by'])->first();

        return $this->taskVisitSaved($task, 'Attendance saved.', $this->saveVisit($request, $same ?? $task->visits()->make(), $data));
    }

    public function updateTaskVisit(Request $request, ServiceTask $task, ServiceVisit $visit)
    {
        $this->openTaskVisit($task, $visit);

        return $this->taskVisitSaved($task, 'Attendance saved.', $this->saveVisit($request, $visit, $this->validateVisit($request, 'An attendance')));
    }

    public function destroyTaskVisit(ServiceTask $task, ServiceVisit $visit)
    {
        $this->openTaskVisit($task, $visit);
        $visit->update(['deleted_at' => now()]);
        AutoEntries::visit($visit);

        return $this->taskVisitSaved($task, 'Attendance removed.');
    }

    private function openTaskVisit(ServiceTask $task, ServiceVisit $visit): void
    {
        abort_if($task->deleted_at || $task->done || $visit->deleted_at || (int) $visit->task_id !== (int) $task->id, 404);
    }

    private function taskVisitSaved(ServiceTask $task, string $done, string $note = '')
    {
        return redirect()->route('service.tasks.show', $task)->with('status', trim($done.' '.$note));
    }

    public function destroyTask(ServiceTask $task)
    {
        abort_if($task->deleted_at, 404);
        $task->update(['deleted_at' => now()]);

        return redirect()->route('service.tasks')->with('status', 'Task deleted.');
    }

    public function addTaskUpdate(Request $request, ServiceTask $task)
    {
        abort_if($task->deleted_at, 404);
        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:5000', 'required_without:photos'],
            'photos' => ['nullable', 'array', 'max:6'],
            'photos.*' => ['file', 'image', 'max:15360'],
        ], ['note.required_without' => 'Write a note or add a photo.', 'photos.max' => 'Six photos at most per update.',
            'photos.*.image' => 'Photos must be pictures (JPG or PNG).', 'photos.*.max' => 'A photo is too big (15 MB at most).']);
        $files = $request->file('photos', []);
        $ids = [];
        if ($files) {
            if (! GoogleDrive::connected()) {
                return back()->withInput()->withErrors(['photos' => 'Google Drive is not connected, so photos cannot be saved. An admin can connect it under Settings > Google Drive.']);
            }
            try {
                $folder = GoogleDrive::folder('Workshop tasks', GoogleDrive::machineFolder($task->machine->unit_id ?? 'No machine'));
                foreach ($files as $i => $file) {
                    $name = 'Task '.$task->id.' - '.now()->format('Ymd-His').'-'.($i + 1).'.'.($file->extension() ?: 'jpg');
                    $ids[] = GoogleDrive::upload($file, $name, $folder);
                }
            } catch (Throwable $e) {
                report($e);

                return back()->withInput()->withErrors(['photos' => 'Google Drive did not take the photos: '.$e->getMessage()]);
            }
        }
        $task->updates()->create(['note' => $data['note'] ?? null, 'photo_ids' => $ids ?: null,
            'added_by' => $request->user()->name, 'added_at' => now()]);

        return redirect()->route('service.tasks.show', $task)->with('status', 'Update added.');
    }

    public function editTaskUpdate(Request $request, ServiceTask $task, ServiceTaskUpdate $update)
    {
        $this->ownUpdate($request, $task, $update);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:5000']]);
        abort_if(blank($data['note'] ?? null) && ! $update->photo_ids, 422, 'An update needs a note or a photo.');
        $update->update(['note' => $data['note'] ?? null, 'edited_by' => $request->user()->name, 'edited_at' => now()]);

        return redirect()->route('service.tasks.show', $task)->with('status', 'Update saved.');
    }

    public function deleteTaskUpdate(Request $request, ServiceTask $task, ServiceTaskUpdate $update)
    {
        $this->ownUpdate($request, $task, $update);
        foreach ($update->photo_ids ?? [] as $id) {
            try {
                GoogleDrive::connected() && GoogleDrive::trash($id);
            } catch (Throwable $e) {
                report($e);
            }
        }
        $update->update(['deleted_at' => now()]);

        return redirect()->route('service.tasks.show', $task)->with('status', 'Update removed.');
    }

    /** An update can be changed by the person who wrote it, or by an admin. */
    private function ownUpdate(Request $request, ServiceTask $task, ServiceTaskUpdate $update): void
    {
        abort_if($task->deleted_at || $update->deleted_at || (int) $update->task_id !== (int) $task->id, 404);
        abort_unless($update->added_by === $request->user()->name || $request->user()->isAdmin(), 403);
    }

    public function doneTask(Request $request, ServiceTask $task)
    {
        abort_if($task->deleted_at, 404);
        $done = ! $task->done;
        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:5000'],
            // Nobody has recorded an attendance: finishing records it, unless the task needed none.
            'visited' => ['nullable', 'boolean'],
            'attended_by' => ['nullable', 'string', 'max:255'],
            ...self::helperRules(),
        ]);
        $note = trim((string) ($data['note'] ?? ''));
        $sheets = '';
        if ($done && $request->boolean('visited', true) && $task->visits()->doesntExist()) {
            $sheets = $this->saveVisit($request, $task->visits()->make(), ['visited_at' => now()->toDateTimeString(), 'work_done' => $note ?: null,
                'attended_by' => ($data['attended_by'] ?? null) ?: $request->user()->name]);
        }
        $task->update(['done' => $done, 'done_by' => $done ? $request->user()->name : null, 'done_at' => $done ? now() : null]);
        if ($note !== '' || ! $done) {
            $task->updates()->create(['note' => $done ? 'Done: '.$note : 'Reopened'.($note !== '' ? ': '.$note : ''),
                'added_by' => $request->user()->name, 'added_at' => now()]);
        }

        return back()->with('status', $done ? trim('Task done. '.$sheets) : 'Task reopened.');
    }

    // ---------------------------------------------------------------- PM due

    private static function dueQuery()
    {
        return DB::table('machine_service_due as d')->join('machines as m', 'm.id', '=', 'd.machine_id')
            ->where('m.hidden', false)->whereNull('m.deleted_at')->where('m.ownership', 'own_fleet');
    }

    public function due(Request $request)
    {
        $tab = array_key_exists($request->query('tab'), self::DUE_TABS) ? $request->query('tab') : 'due';
        $today = today()->toDateString();
        $soonEnd = today()->addDays(30)->toDateString();
        $q = trim((string) $request->query('q'));
        $rows = self::dueQuery()
            ->select('d.*', 'm.model', 'm.machine_type', 'm.current_hourmeter')
            ->when($tab === 'overdue', fn ($w) => $w->where('d.overdue', 1))
            ->when($tab === 'due', fn ($w) => $w->where(fn ($x) => $x->where('d.overdue', 1)->orWhere('d.next_pm_due', '<=', $soonEnd)))
            ->when($tab === 'soon', fn ($w) => $w->where('d.overdue', 0)->whereBetween('d.next_pm_due', [$today, $soonEnd]))
            ->when($q !== '', fn ($w) => $w->where(fn ($s) => $s->where('d.unit_id', 'like', '%'.$q.'%')->orWhere('m.model', 'like', '%'.$q.'%')))
            ->orderByRaw('d.next_pm_due is null, d.next_pm_due')->orderBy('d.unit_id')->get();
        $counts = [
            'due' => self::dueQuery()->where(fn ($x) => $x->where('d.overdue', 1)->orWhere('d.next_pm_due', '<=', $soonEnd))->count(),
            'overdue' => self::dueQuery()->where('d.overdue', 1)->count(),
            'soon' => self::dueQuery()->where('d.overdue', 0)->whereBetween('d.next_pm_due', [$today, $soonEnd])->count(),
            'all' => self::dueQuery()->count(),
        ];
        // Current job per machine, for the "on rent" column.
        $jobs = RentalJob::onRentNow()->with('client')
            ->whereIn('machine_id', $rows->pluck('machine_id'))->orderBy('end_date')->get()->keyBy('machine_id');

        return view('service.due', compact('rows', 'tab', 'counts', 'jobs', 'q'));
    }

    // ---------------------------------------------------------------- Reports

    public function reports(Request $request)
    {
        $kind = $request->query('kind') === 'all' || array_key_exists($request->query('kind'), InspectionReport::KINDS) ? $request->query('kind') : 'pm';
        $f = $this->filterValues($request);
        $reports = InspectionReport::live()->with('machine')
            ->when($kind !== 'all', fn ($w) => $w->where('kind', $kind))
            ->when(in_array($request->query('status'), ['draft', 'completed'], true), fn ($w) => $w->where('status', $request->query('status')))
            ->when(in_array($request->query('type'), ['boom_lift', 'scissor_lift', 'awp'], true), fn ($w) => $w->where('machine_type', $request->query('type')))
            ->tap(fn ($w) => $this->applyFilters($w, ['q' => ''] + $f, 'date(report_date)', [], 'customer'))
            ->when($f['q'] !== '', function ($w) use ($f) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $f['q']).'%';
                $w->where(fn ($s) => $s->where('report_no', 'like', $like)->orWhere('customer', 'like', $like)->orWhere('site_location', 'like', $like)
                    ->orWhere('inspected_by_name', 'like', $like)->orWhere('client_model', 'like', $like)->orWhere('client_serial_no', 'like', $like)
                    ->orWhereHas('machine', fn ($m) => $m->where('unit_id', 'like', $like)));
            })
            ->tap(fn ($w) => $this->applySort($w, $request, ['no' => 'report_no', 'date' => 'report_date', 'kind' => 'kind', 'hours' => 'hourmeter',
                'unit' => '(select unit_id from machines where machines.id = inspection_reports.machine_id)'],
                fn ($d) => $d->orderByDesc('report_date')->orderByDesc('id'), 'inspection_reports.id'))
            ->paginate($f['per'])->withQueryString();
        $counts = InspectionReport::live()->select('kind', DB::raw('count(*) n'))->groupBy('kind')->pluck('n', 'kind');
        $counts['all'] = $counts->sum();

        $drafts = InspectionReport::live()->when($kind !== 'all', fn ($w) => $w->where('kind', $kind))->where('status', 'draft')->count();
        $waiting = self::waiting();

        return view('service.reports', compact('reports', 'kind', 'counts', 'f', 'drafts', 'waiting'));
    }

    /**
     * Own fleet machines waiting for an inspection after DEMOB (update-60): ['receiving' => rows, 'pdi' => rows],
     * each row {machine, stage, note, since, draft (an open draft of that kind, if any)}.
     */
    public static function waiting(): array
    {
        $machines = Machine::rentable()->where('ownership', 'own_fleet')->orderBy('unit_id')->get(['id', 'unit_id', 'model'])->keyBy('id');
        $stages = \App\Support\Readiness::stages($machines->keys());
        $drafts = InspectionReport::live()->where('status', 'draft')->whereIn('kind', ['receiving', 'pdi'])->whereIn('machine_id', array_keys($stages))
            ->orderByDesc('id')->get(['id', 'report_no', 'kind', 'machine_id'])->groupBy(fn ($r) => $r->kind.'-'.$r->machine_id);
        $out = ['receiving' => collect(), 'pdi' => collect()];
        foreach ($machines as $id => $m) {
            $st = $stages[$id] ?? null;
            $kind = match ($st?->stage) { 'ri' => 'receiving', 'pdi', 'pdi_old' => 'pdi', default => null };
            if ($kind) {
                $out[$kind]->push((object) ['machine' => $m, 'stage' => $st->stage, 'note' => $st->note, 'since' => $st->since,
                    'draft' => $drafts->get($kind.'-'.$id)?->first()]);
            }
        }

        return $out;
    }

    /**
     * Counts for the overdue cards on Home (zul 28 Dec): the same machines as Service Due > Overdue and the RI / PDI
     * waiting lists on the PM page. RI and PDI have no due date, so a machine waiting for one counts as overdue.
     *
     * @return array{pm: int, ri: int, pdi: int}
     */
    public static function overdueCounts(): array
    {
        $waiting = self::waiting();

        return ['pm' => self::dueQuery()->where('d.overdue', 1)->count(), 'ri' => $waiting['receiving']->count(), 'pdi' => $waiting['pdi']->count()];
    }

    // ---------------------------------------------------------------- PMA

    public function pma(Request $request)
    {
        $tab = array_key_exists($request->query('tab'), self::PMA_TABS) ? $request->query('tab') : 'expired';
        $owner = 'own_fleet'; // PMA is monitored for own fleet only (zul 19 Dec)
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

    /** One line for a service call alert: client and the reported problem. */
    private static function callSummary(ServiceCall $call): string
    {
        $what = $call->issue;

        return trim(($call->job?->client?->name ?? '').($what ? ' · '.mb_strimwidth((string) $what, 0, 140, '…') : ''), ' ·');
    }
}
