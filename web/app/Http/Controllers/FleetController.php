<?php

namespace App\Http\Controllers;

use App\Support\Notify;
use App\Models\InspectionReport;
use App\Models\Machine;
use App\Models\RentalJob;
use App\Support\Access;
use App\Support\Availability;
use App\Support\Depots;
use App\Support\GoogleDrive;
use App\Support\TableColumns;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Fleet: every machine with its status today, PMA and service due; details, add and edit. */
class FleetController extends Controller
{
    public const TABS = ['all' => 'All active', 'ready' => 'Rental ready', 'rented' => 'On rental', 'service' => 'In service', 'inactive' => 'Inactive', 'deleted' => 'Deleted'];

    public const TYPES = ['boom_lift' => 'Boom lift', 'scissor_lift' => 'Scissor lift', 'awp' => 'AWP (mast lift)', 'other' => 'Other'];

    /** The "create a new category" choice in the form's category list. */
    public const NEW_CATEGORY = '__new';

    public const OWNERSHIP = ['own_fleet' => 'Own fleet', 'cross_rent' => 'Cross rent'];

    /** Sort keys for the list, each a value read off a row. */
    public const DOCS = ['pma_certificate_url' => 'PMA certificate', 'operator_manual_url' => 'Operator manual',
        'parts_manual_url' => 'Parts manual', 'service_manual_url' => 'Service manual'];

    private const SORT = ['unit', 'model', 'category', 'type', 'owner', 'status', 'depot', 'hours', 'pma', 'pm'];

    public function index(Request $request)
    {
        // Deleted machines are for the people who can restore them.
        $tabs = Access::allows($request->user(), 'master', 'edit') ? self::TABS : array_diff_key(self::TABS, ['deleted' => 1]);
        $tab = array_key_exists($request->query('tab'), $tabs) ? $request->query('tab') : 'all';
        $type = array_key_exists($request->query('type'), self::TYPES) ? $request->query('type') : null;
        // Own fleet by default (zul 17 Dec); the toggle switches to cross rent. Counts follow the toggle.
        $owner = Availability::owner($request->query('owner'));
        $model = trim((string) $request->query('model', '')) ?: null;
        $category = trim((string) $request->query('category', '')) ?: null; // 'none' = not set yet
        $q = trim((string) $request->query('q', '')) ?: null;
        // Own fleet only (zul 28 Dec): a depot id, 'rental' (at a rental site) or 'none' (not set yet).
        $depots = Depots::names();
        $depot = (string) $request->query('depot');
        $depot = $owner === 'own_fleet' && (in_array($depot, ['rental', 'none'], true) || $depots->has($depot)) ? $depot : null;
        $today = CarbonImmutable::today();

        $all = Availability::check($today, $today, null, null, $owner);
        $list = fn ($machines, string $state) => $machines->where('ownership', $owner)->with('serviceDue')->orderBy('unit_id')->get()
            ->map(fn ($m) => (object) ['machine' => $m, 'state' => $state, 'jobs' => collect(), 'freeFrom' => null, 'note' => null]);
        $inactive = $list(Machine::where('hidden', true), 'inactive');
        $deleted = isset($tabs['deleted']) ? $list(Machine::onlyTrashed(), 'deleted') : collect();
        $counts = $all->countBy('state');
        $counts['all'] = $all->count();
        $counts['inactive'] = $inactive->count();
        $counts['deleted'] = $deleted->count();

        $rows = (match ($tab) { 'inactive' => $inactive, 'deleted' => $deleted, default => $all })
            ->when(! in_array($tab, ['all', 'inactive', 'deleted'], true), fn ($c) => $c->where('state', $tab))
            ->when($type, fn ($c) => $c->filter(fn ($r) => $r->machine->machine_type === $type))
            ->when($model, fn ($c) => $c->filter(fn ($r) => $r->machine->model === $model))
            ->when($category, fn ($c) => $c->filter(fn ($r) => $r->machine->category === ($category === 'none' ? null : $category)))
            ->when($depot, fn ($c) => $c->filter(fn ($r) => $depot === ($r->state === 'rented' ? 'rental' : (string) ($r->machine->depot_id ?? 'none'))))
            ->when($q, fn ($c) => $c->filter(fn ($r) => stripos($r->machine->unit_id.' '.$r->machine->model.' '.$r->machine->category.' '.$r->machine->serial_no.' '.$r->machine->pma_no, $q) !== false));

        // The sort keys are the column keys: a list is never sorted by a column the person does not see.
        $cols = TableColumns::shown($request->user(), 'fleet');
        $sort = in_array($request->query('sort'), array_intersect(self::SORT, $cols), true) ? $request->query('sort') : null;
        if ($sort) {
            $order = array_flip(array_keys(Availability::STATES));
            $key = fn ($r) => match ($sort) {
                'unit' => strtolower($r->machine->unit_id),
                'model' => strtolower((string) $r->machine->model),
                // The order of the category lists; machines without a category last.
                'category' => $r->machine->category ? Machine::categoryOrder($r->machine->category) : [10, 0, ''],
                'type' => $r->machine->machine_type,
                'owner' => $r->machine->ownership,
                'status' => $order[$r->state] ?? 9,
                // Depots by name, then rental sites, then machines without a depot.
                'depot' => ($site = Depots::site($r)) !== null ? [1, strtolower($site)] : ($r->machine->depot_id ? [0, strtolower((string) $depots->get($r->machine->depot_id))] : [2, '']),
                'hours' => (float) $r->machine->current_hourmeter,
                'pma' => $r->machine->pma_expiry?->format('Ymd') ?? '99999999',
                'pm' => $r->machine->serviceDue?->next_pm_due?->format('Ymd') ?? '99999999',
            };
            $rows = $request->query('dir') === 'desc' ? $rows->sortByDesc($key) : $rows->sortBy($key);
        }

        return view('fleet.index', [
            'rows' => $rows->values(), 'tab' => $tab, 'tabs' => $tabs, 'counts' => $counts, 'type' => $type, 'owner' => $owner, 'model' => $model, 'category' => $category, 'q' => $q,
            'depot' => $depot, 'depots' => $depots, 'models' => Availability::models(), 'categories' => Availability::categories(),
            'cols' => $cols, 'ownCols' => TableColumns::isOwn($request->user(), 'fleet'),
        ]);
    }

    /** Every machine ticked "Track MMHE e-Pass", inactive and cross rent ones included: Active and Expired lists (zul 23 Dec). */
    public function epass()
    {
        [$active, $expired] = Machine::where('mmhe_epass_tracked', true)->whereNotNull('mmhe_epass_expiry')->orderBy('unit_id')->get()
            ->partition(fn ($m) => $m->epassDays() >= 0);

        return view('fleet.epass', [
            'active' => $active->sortBy(fn ($m) => $m->epassDays())->values(),
            'expired' => $expired->sortByDesc(fn ($m) => $m->epassDays())->values(),
        ]);
    }

    public function show(Machine $machine)
    {
        $machine->load('serviceDue');
        $today = CarbonImmutable::today();
        $status = Availability::check($today, $today, null)->first(fn ($r) => $r->machine->id === $machine->id);
        $jobs = RentalJob::live()->with('client', 'movements')->where('machine_id', $machine->id)->orderByDesc('start_date')->limit(10)->get();
        $next = $jobs->where('status', 'confirmed')->filter(fn ($j) => $j->start_date->gt($today))->sortBy('start_date')->first();
        $tasks = DB::table('service_tasks')->where('machine_id', $machine->id)->whereNull('deleted_at')
            ->orderBy('done')->orderByDesc('added_at')->limit(8)->get();
        // The page switches between the latest 10 PMs and the latest 10 of every kind (zul 28 Dec).
        $latest = fn ($q) => $q->where('machine_id', $machine->id)->orderByDesc('report_date')->orderByDesc('id')->limit(10)->get(['id', 'report_no', 'machine_type', 'status', 'kind', 'inspection_type', 'report_date', 'hourmeter', 'customer', 'pdf_url']);
        $reports = ['pm' => $latest(InspectionReport::live()->pmWork()), 'all' => $latest(InspectionReport::live())];

        $lastPm = $machine->lastPm();
        $reading = $machine->latestReading();

        return view('fleet.show', compact('machine', 'status', 'jobs', 'next', 'tasks', 'reports', 'lastPm', 'reading'));
    }

    public function create()
    {
        return view('fleet.form', ['m' => new Machine(['machine_type' => 'boom_lift', 'ownership' => 'own_fleet', 'in_fleet' => true]), ...$this->lists()]);
    }

    public function edit(Machine $machine)
    {
        return view('fleet.form', ['m' => $machine, 'blockers' => $machine->deleteBlockers(), ...$this->lists()]);
    }

    public function store(Request $request)
    {
        $machine = Machine::create($this->validated($request, null));
        if ($error = $this->uploadDocs($request, $machine)) {
            return redirect()->route('fleet.edit', $machine)->with('error', $machine->unit_id.' was added, but '.$error);
        }

        return redirect()->route('fleet.show', $machine)->with('status', $machine->unit_id.' added to the fleet.');
    }

    public function update(Request $request, Machine $machine)
    {
        $oldPma = $machine->pma_expiry;
        $machine->update($this->validated($request, $machine));
        if ($machine->monitored() && $machine->pma_expiry && (! $oldPma || $machine->pma_expiry->gt($oldPma))) {
            Notify::pmaRenewed($machine, $request->user());
        }
        if ($error = $this->uploadDocs($request, $machine)) {
            return redirect()->route('fleet.edit', $machine)->with('error', 'Details saved, but '.$error);
        }

        return redirect()->route('fleet.show', $machine)->with('status', 'Saved.');
    }

    /** Out of the fleet (zul 28 Dec, update-131). Nothing else is removed: past records keep the machine, and it can be restored. */
    public function destroy(Request $request, Machine $machine)
    {
        if ($why = $machine->deleteBlockers()) {
            return redirect()->route('fleet.edit', $machine)->with('error', $machine->unit_id.' was not deleted: '.implode(', ', $why).'.');
        }
        $machine->forceFill(['deleted_at' => now(), 'deleted_by' => $request->user()->name])->save();

        return redirect()->route('fleet', $machine->ownership === 'own_fleet' ? [] : ['owner' => $machine->ownership])
            ->with('status', $machine->unit_id.' deleted. You can restore it from the Deleted tab.');
    }

    /** Back as it was, Active or Inactive. */
    public function restore(Machine $machine)
    {
        $machine->forceFill(['deleted_at' => null, 'deleted_by' => null])->save();

        return redirect()->route('fleet.show', $machine)->with('status', $machine->unit_id.' is back in the fleet.');
    }

    /** Power options to pick from on the machine form, the same as on the service reports. */
    public static function powers(?string $type): array
    {
        return ['awp' => ['DC', 'AC']][$type] ?? ['DC', 'RT'];
    }

    private function validated(Request $request, ?Machine $machine): array
    {
        $deletedId = Machine::onlyTrashed()->where('unit_id', trim((string) $request->input('unit_id')))->exists();
        $data = $request->validate([
            'category' => ['nullable', 'string', 'max:60'],
            'category_new' => ['exclude_unless:category,'.self::NEW_CATEGORY, 'required', 'string', 'max:60', 'not_in:none,None'],
            'unit_id' => ['required', 'string', 'max:190', Rule::unique('machines', 'unit_id')->ignore($machine?->id)],
            'model' => ['nullable', 'string', 'max:255'],
            'serial_no' => ['nullable', 'string', 'max:255'],
            'machine_type' => ['required', Rule::in(array_keys(self::TYPES))],
            'boom_type' => ['nullable', Rule::in(self::powers($request->input('machine_type')))],
            'ownership' => ['required', Rule::in(array_keys(self::OWNERSHIP))],
            'depot_id' => ['nullable', 'integer', Rule::exists('depots', 'id')],
            'engine_model' => ['nullable', 'string', 'max:255'],
            'manufacture_year' => ['nullable', 'integer', 'min:1980', 'max:'.(date('Y') + 1)],
            'own_date' => ['nullable', 'date'],
            'pma_no' => ['nullable', 'string', 'max:255'],
            'pma_expiry' => ['nullable', 'date'],
            'pma_renewal_status' => ['nullable', 'string', 'max:255'],
            'pma_renewal_submitted' => ['nullable', 'date'],
            'pma_certificate_url' => ['nullable', 'url:http,https', 'max:2000'],
            'mmhe_epass_tracked' => ['nullable', 'boolean'],
            'mmhe_epass_expiry' => ['nullable', 'required_if_accepted:mmhe_epass_tracked', 'date'],
            'operator_manual_url' => ['nullable', 'url:http,https', 'max:2000'],
            'parts_manual_url' => ['nullable', 'url:http,https', 'max:2000'],
            'service_manual_url' => ['nullable', 'url:http,https', 'max:2000'],
            'in_fleet' => ['nullable', 'boolean'],
            ...collect(self::DOCS)->keys()->mapWithKeys(fn ($f) => [$f.'_file' => ['nullable', 'file', 'max:51200',
                'mimes:pdf,jpg,jpeg,png,doc,docx,xls,xlsx']])->all(),
            'active' => ['required', 'boolean'],
        ], ['boom_type.in' => 'Pick a power option that fits this machine type.', 'unit_id.unique' => $deletedId ? 'A deleted machine has this ID. Restore it from Fleet > Deleted.' : 'Another machine already has this ID.', 'mmhe_epass_expiry.required_if_accepted' => 'Pick the MMHE e-Pass expiry date.',
            'category_new.required' => 'Type a name for the new category, or pick one from the list.', 'category_new.not_in' => 'Pick another name for the category.', '*.url' => 'This must be a web link (https://...).',
            '*_file.max' => 'The file is too big (50 MB at most).', '*_file.mimes' => 'Upload a PDF, picture, Word or Excel file.']);
        foreach (array_keys(self::DOCS) as $f) {
            unset($data[$f.'_file']);
        }
        $data['unit_id'] = trim($data['unit_id']);
        if (($data['category'] ?? null) === self::NEW_CATEGORY) {
            // Typed in a slightly different way ("scissor electric 19")? Then it is the category we already have.
            $key = fn ($c) => preg_replace('/[^\p{L}\p{N}]/u', '', mb_strtolower($c));
            $name = trim(preg_replace('/\s+/u', ' ', $data['category_new']));
            $data['category'] = $this->categories()->first(fn ($c) => $key($c) === $key($name)) ?? $name;
        }
        unset($data['category_new']);
        $data['mmhe_epass_tracked'] = $request->boolean('mmhe_epass_tracked');
        if (! $data['mmhe_epass_tracked']) {
            unset($data['mmhe_epass_expiry']); // Unticked: the last date stays, ready for when it is ticked again.
        }
        if ($data['ownership'] !== 'own_fleet') {
            $data['depot_id'] = null; // depots are for our own machines
        }
        $data['in_fleet'] = $request->boolean('in_fleet');
        $data['hidden'] = ! $request->boolean('active');
        unset($data['active']);

        return $data;
    }

    /**
     * Files picked on the form go to Google Drive (Rental Track / Machines / <unit ID>), and the
     * document link then points at the new file. Returns an error text when an upload failed.
     */
    private function uploadDocs(Request $request, Machine $machine): ?string
    {
        $files = collect(self::DOCS)->filter(fn ($l, $f) => $request->hasFile($f.'_file'));
        if ($files->isEmpty()) {
            return null;
        }
        if (! GoogleDrive::connected()) {
            return 'the files were not uploaded: Google Drive is not connected.';
        }
        try {
            $folder = GoogleDrive::machineFolder($machine->unit_id);
            foreach ($files as $f => $label) {
                $file = $request->file($f.'_file');
                $name = $machine->unit_id.' - '.$label.' - '.now()->format('Y-m-d').'.'.strtolower($file->getClientOriginalExtension() ?: $file->extension());
                $machine->{$f} = GoogleDrive::viewLink(GoogleDrive::upload($file, $name, $folder));
                $machine->save();
            }
        } catch (\Throwable $e) {
            report($e);

            return 'an upload to Google Drive failed: '.$e->getMessage();
        }

        return null;
    }

    /** Every category in use, inactive machines included: what the form offers. */
    private function categories(): \Illuminate\Support\Collection
    {
        return Machine::whereNotNull('category')->where('category', '!=', '')->distinct()->pluck('category')->sortBy(fn ($c) => Machine::categoryOrder($c))->values();
    }

    private function lists(): array
    {
        return [
            'depots' => DB::table('depots')->orderBy('name')->get(),
            'categories' => $this->categories(),
            'models' => Machine::whereNotNull('model')->distinct()->orderBy('model')->pluck('model'),
        ];
    }
}
