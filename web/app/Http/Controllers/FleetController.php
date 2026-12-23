<?php

namespace App\Http\Controllers;

use App\Support\Notify;
use App\Models\Machine;
use App\Models\RentalJob;
use App\Support\Availability;
use App\Support\GoogleDrive;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Fleet: every machine with its status today, PMA and service due; details, add and edit. */
class FleetController extends Controller
{
    public const TABS = ['all' => 'All active', 'ready' => 'Rental ready', 'rented' => 'On rental', 'service' => 'In service', 'inactive' => 'Inactive'];

    public const TYPES = ['boom_lift' => 'Boom lift', 'scissor_lift' => 'Scissor lift', 'awp' => 'AWP (mast lift)', 'other' => 'Other'];

    public const OWNERSHIP = ['own_fleet' => 'Own fleet', 'cross_rent' => 'Cross rent'];

    /** Sort keys for the list, each a value read off a row. */
    public const DOCS = ['pma_certificate_url' => 'PMA certificate', 'operator_manual_url' => 'Operator manual',
        'parts_manual_url' => 'Parts manual', 'service_manual_url' => 'Service manual'];

    private const SORT = ['unit', 'model', 'category', 'type', 'owner', 'status', 'hours', 'pma', 'pm'];

    public function index(Request $request)
    {
        $tab = array_key_exists($request->query('tab'), self::TABS) ? $request->query('tab') : 'all';
        $type = array_key_exists($request->query('type'), self::TYPES) ? $request->query('type') : null;
        // Own fleet by default (zul 17 Dec); the toggle switches to cross rent. Counts follow the toggle.
        $owner = Availability::owner($request->query('owner'));
        $model = trim((string) $request->query('model', '')) ?: null;
        $category = trim((string) $request->query('category', '')) ?: null; // 'none' = not set yet
        $q = trim((string) $request->query('q', '')) ?: null;
        $today = CarbonImmutable::today();

        $all = Availability::check($today, $today, null, null, $owner);
        $inactive = Machine::where('hidden', true)->where('ownership', $owner)->with('serviceDue')->orderBy('unit_id')->get()
            ->map(fn ($m) => (object) ['machine' => $m, 'state' => 'inactive', 'jobs' => collect(), 'freeFrom' => null, 'note' => null]);
        $counts = $all->countBy('state');
        $counts['all'] = $all->count();
        $counts['inactive'] = $inactive->count();

        $rows = ($tab === 'inactive' ? $inactive : $all)
            ->when(! in_array($tab, ['all', 'inactive'], true), fn ($c) => $c->where('state', $tab))
            ->when($type, fn ($c) => $c->filter(fn ($r) => $r->machine->machine_type === $type))
            ->when($model, fn ($c) => $c->filter(fn ($r) => $r->machine->model === $model))
            ->when($category, fn ($c) => $c->filter(fn ($r) => $r->machine->category === ($category === 'none' ? null : $category)))
            ->when($q, fn ($c) => $c->filter(fn ($r) => stripos($r->machine->unit_id.' '.$r->machine->model.' '.$r->machine->category.' '.$r->machine->serial_no.' '.$r->machine->pma_no, $q) !== false));

        $sort = in_array($request->query('sort'), self::SORT, true) ? $request->query('sort') : null;
        if ($sort) {
            $order = array_flip(array_keys(Availability::STATES));
            $key = fn ($r) => match ($sort) {
                'unit' => strtolower($r->machine->unit_id),
                'model' => strtolower((string) $r->machine->model),
                // Natural order (19 before 100); machines without a category last.
                'category' => $r->machine->category ? preg_replace_callback('/\d+$/', fn ($d) => str_pad($d[0], 4, '0', STR_PAD_LEFT), $r->machine->category) : '~',
                'type' => $r->machine->machine_type,
                'owner' => $r->machine->ownership,
                'status' => $order[$r->state] ?? 9,
                'hours' => (float) $r->machine->current_hourmeter,
                'pma' => $r->machine->pma_expiry?->format('Ymd') ?? '99999999',
                'pm' => $r->machine->serviceDue?->next_pm_due?->format('Ymd') ?? '99999999',
            };
            $rows = $request->query('dir') === 'desc' ? $rows->sortByDesc($key) : $rows->sortBy($key);
        }

        return view('fleet.index', [
            'rows' => $rows->values(), 'tab' => $tab, 'counts' => $counts, 'type' => $type, 'owner' => $owner, 'model' => $model, 'category' => $category, 'q' => $q,
            'models' => Availability::models(), 'categories' => Availability::categories(),
        ]);
    }

    public function show(Machine $machine)
    {
        $machine->load('serviceDue');
        $today = CarbonImmutable::today();
        $status = Availability::check($today, $today, null)->first(fn ($r) => $r->machine->id === $machine->id);
        $jobs = RentalJob::live()->with('client')->where('machine_id', $machine->id)->orderByDesc('start_date')->limit(10)->get();
        $next = $jobs->where('status', 'confirmed')->filter(fn ($j) => $j->start_date->gt($today))->sortBy('start_date')->first();
        $tasks = DB::table('service_tasks')->where('machine_id', $machine->id)->whereNull('deleted_at')
            ->orderBy('done')->orderByDesc('added_at')->limit(8)->get();
        $reports = DB::table('inspection_reports')->where('machine_id', $machine->id)->whereNull('deleted_at')
            ->orderByDesc('report_date')->limit(10)->get(['id', 'report_no', 'status', 'kind', 'inspection_type', 'report_date', 'hourmeter', 'customer', 'pdf_url']);

        return view('fleet.show', compact('machine', 'status', 'jobs', 'next', 'tasks', 'reports'));
    }

    public function create()
    {
        return view('fleet.form', ['m' => new Machine(['machine_type' => 'boom_lift', 'ownership' => 'own_fleet', 'in_fleet' => true]), ...$this->lists()]);
    }

    public function edit(Machine $machine)
    {
        return view('fleet.form', ['m' => $machine, ...$this->lists()]);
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

    private function validated(Request $request, ?Machine $machine): array
    {
        if ($request->input('platform_height') === 'other') {
            $request->merge(['platform_height' => $request->input('platform_height_other')]);
        }
        // The category is made from type, boom style, power and height: none of them, or all of them.
        $boom = $request->input('machine_type') === 'boom_lift';
        $categorised = $request->input('machine_type') !== 'other' && ($request->filled('power') || $request->filled('platform_height') || ($boom && $request->filled('boom_style')));
        $data = $request->validate([
            'boom_style' => [Rule::requiredIf($categorised && $boom), 'nullable', Rule::in(array_keys(Machine::BOOM_STYLES))],
            'power' => [Rule::requiredIf($categorised), 'nullable', Rule::in(array_keys(Machine::POWERS))],
            'platform_height' => [Rule::requiredIf($categorised), 'nullable', 'integer', 'min:10', 'max:250'],
            'unit_id' => ['required', 'string', 'max:190', Rule::unique('machines', 'unit_id')->ignore($machine?->id)],
            'model' => ['nullable', 'string', 'max:255'],
            'serial_no' => ['nullable', 'string', 'max:255'],
            'machine_type' => ['required', Rule::in(array_keys(self::TYPES))],
            'boom_type' => ['nullable', 'string', 'max:255'],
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
            'mmhe_epass' => ['nullable', 'string', 'max:255'],
            'operator_manual_url' => ['nullable', 'url:http,https', 'max:2000'],
            'parts_manual_url' => ['nullable', 'url:http,https', 'max:2000'],
            'service_manual_url' => ['nullable', 'url:http,https', 'max:2000'],
            'in_fleet' => ['nullable', 'boolean'],
            ...collect(self::DOCS)->keys()->mapWithKeys(fn ($f) => [$f.'_file' => ['nullable', 'file', 'max:51200',
                'mimes:pdf,jpg,jpeg,png,doc,docx,xls,xlsx']])->all(),
            'active' => ['required', 'boolean'],
        ], ['unit_id.unique' => 'Another machine already has this ID.',
            'boom_style.required' => 'Pick telescopic or articulating to complete the category.', 'power.required' => 'Pick electric or diesel to complete the category.',
            'platform_height.required' => 'Pick the platform height to complete the category.', 'platform_height.*' => 'Enter the height in feet, 10 to 250.', '*.url' => 'This must be a web link (https://...).',
            '*_file.max' => 'The file is too big (50 MB at most).', '*_file.mimes' => 'Upload a PDF, picture, Word or Excel file.']);
        foreach (array_keys(self::DOCS) as $f) {
            unset($data[$f.'_file']);
        }
        $data['unit_id'] = trim($data['unit_id']);
        if (! $boom) {
            $data['boom_style'] = null;
        }
        if ($data['machine_type'] === 'other') {
            $data['power'] = $data['platform_height'] = null;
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

    private function lists(): array
    {
        return [
            'depots' => DB::table('depots')->orderBy('name')->get(),
            'heights' => collect(Machine::HEIGHTS)->merge(Machine::whereNotNull('platform_height')->distinct()->pluck('platform_height')),
            'models' => Machine::whereNotNull('model')->distinct()->orderBy('model')->pluck('model'),
        ];
    }
}
