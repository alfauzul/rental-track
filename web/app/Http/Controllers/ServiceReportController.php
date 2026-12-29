<?php

namespace App\Http\Controllers;

use App\Hr\AutoEntries;
use App\Http\Controllers\Concerns\KeepsPhotos;
use App\Models\InspectionReport;
use App\Models\Machine;
use App\Models\Photo;
use App\Models\RentalJob;
use App\Models\Staff;
use App\Support\Access;
use App\Support\Checklists;
use App\Support\GoogleDrive;
use App\Support\Notify;
use App\Support\PmPdi;
use App\Support\ReportPdf;
use App\Support\RiCopy;
use App\Support\ServerFiles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * PM / PDI / Receiving / Others reports made in the app: save as draft and resume, complete (all checklist items
 * answered + inspector's signature), then the PDF is made (boom / scissor layouts) and kept locally and on Drive.
 */
class ServiceReportController extends Controller
{
    use KeepsPhotos;

    public function create(Request $request)
    {
        $kind = array_key_exists($request->query('kind'), InspectionReport::KINDS) ? $request->query('kind') : 'pm';
        $report = new InspectionReport(['kind' => $kind, 'status' => 'draft', 'report_date' => now(), 'inspected_by_name' => $request->user()->name,
            'machine_id' => $request->integer('machine') ?: null]);

        return $this->form($report);
    }

    public function show(InspectionReport $report)
    {
        abort_if($report->deleted_at, 404);
        $report->load('machine', 'job.client', 'photos', 'combinedPm', 'combinedPdi');

        $answers = $report->answers();

        return view('service.report', ['report' => $report, 'parts' => $report->parts(), 'answers' => $answers,
            'batteries' => $report->batteries(), 'sections' => Checklists::supports($report->machine_type) ? $report->sectionsFor($answers) : []]);
    }

    public function edit(Request $request, InspectionReport $report)
    {
        abort_if($report->deleted_at, 404);
        if (! $report->isDraft()) {
            return redirect()->route('service.reports.show', $report)->with('status', $report->report_no.' is completed. '.($request->user()->can('reopen-reports') ? 'Tap Reopen to correct it.' : 'An admin or Service Supervisor can reopen it.'));
        }

        if ($report->combinedPm) {
            return redirect()->route('service.reports.edit', $report->combinedPm)->with('status', $report->report_no.' is made from this PM. Correct it here: the PDI follows when you complete the PM.');
        }

        return $this->form($report);
    }

    /** The PDI form asks which RI checklist it can copy for this machine and date (update-143). */
    public function riChecklist(Request $request)
    {
        $data = $request->validate(['machine' => ['required', 'integer'], 'date' => ['required', 'date']]);
        ['ri' => $ri, 'why' => $why] = RiCopy::find((int) $data['machine'], \Carbon\CarbonImmutable::parse($data['date']));

        return response()->json(['ri' => $ri ? RiCopy::fields($ri) : null, 'why' => $why]);
    }

    private function form(InspectionReport $report)
    {
        $machine = $report->machine_id ? Machine::withTrashed()->find($report->machine_id) : null;
        // Own fleet only: cross rent machines are not serviced by us (zul 19 Dec). A draft keeps its machine.
        $machines = Machine::withTrashed()->where(fn ($q) => $q->where(fn ($o) => $o->where('ownership', 'own_fleet')->whereNull('deleted_at'))->when($report->machine_id, fn ($w) => $w->orWhere('id', $report->machine_id)))
            ->orderBy('unit_id')->get(['id', 'unit_id', 'model', 'serial_no', 'machine_type', 'boom_type', 'current_hourmeter', 'hidden']);
        $guess = $machines->mapWithKeys(fn ($m) => [$m->id => Checklists::guessPower($m->machine_type, $m->model, $m->boom_type)])->filter()->all();
        if ($report->exists && $machine) {
            // The machine it is saved with: the report's own type and power option.
            $machines->firstWhere('id', $machine->id)?->setAttribute('machine_type', $report->machine_type);
            $known = Checklists::guessPower($report->machine_type, $machine->model, $machine->boom_type);
            $guess[$machine->id] = $known === null ? '' : $this->ownPower($report, $machine, null);
        }

        return view('service.report-form', [
            'report' => $report,
            'machines' => $machines,
            // Own machines: power option from Fleet, else from the model; it is only open to pick when neither gives one (zul 29 Dec).
            'power' => $report->exists ? ($machine ? $this->ownPower($report, $machine, $report->power()) : $report->power()) : null,
            'ownMachine' => $machine,
            'guess' => $guess,
            'team' => Staff::serviceTeam($report->helpers ?? []),
            'jobs' => $this->currentJobs(),
            'type' => $report->exists ? $report->machine_type : ($machine->machine_type ?? null),
            'answers' => $report->exists ? $report->answers() : [],
            'batteries' => $report->exists ? $report->batteries() : collect(),
            'parts' => $report->exists ? $report->parts() : collect(),
            'photos' => $report->exists ? $report->photos()->get()->groupBy('slot') : collect(),
            'drive' => GoogleDrive::connected(),
        ]);
    }

    /** An own machine's power option is not typed on the report: Fleet's, else the draft's own, else from the model; $picked only counts when the machine gives none. */
    private function ownPower(InspectionReport $report, Machine $machine, ?string $picked): ?string
    {
        if ($set = Checklists::setPower($report->machine_type, $machine->boom_type)) {
            return $set;
        }
        $guess = Checklists::guessPower($report->machine_type, $machine->model);

        return $guess === null ? $picked : ($report->power() ?? $guess);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request, null);
        $client = ! empty($data['client_machine']);
        $machine = $client ? null : Machine::findOrFail($data['machine_id']);
        $type = $client ? $data['client_type'] : $machine->machine_type;

        $report = DB::transaction(function () use ($data, $machine, $type, $client, $request) {
            $report = InspectionReport::create([
                'report_no' => InspectionReport::nextNumber($type),
                'machine_id' => $machine?->id, 'client_machine' => $client, 'machine_type' => Checklists::supports($type) ? $type : 'other',
                'kind' => $data['kind'], 'status' => 'draft', 'report_date' => $data['report_date'], 'inspected_by_email' => $request->user()->email,
            ]);
            $this->fill($report, $data, $request, $machine);

            return $report;
        });

        return $this->after($request, $report);
    }

    public function update(Request $request, InspectionReport $report)
    {
        abort_if($report->deleted_at, 404);
        if (! $report->isDraft()) {
            // Sent again after it was completed (e.g. Complete pressed twice, or Back then Complete): just show it.
            return redirect()->route('service.reports.show', $report)->with('completed', $report->report_no);
        }
        abort_if($report->combined_pm_id, 403); // follows its PM (PmPdi)
        $data = $this->validated($request, $report);
        $was = $report->report_no;
        $files = $report->photos()->exists() || GoogleDrive::idFrom($report->pdf_url);
        $oldFolder = $files && GoogleDrive::connected() && $this->machineChanges($report, $data) ? rescue(fn () => [$report->driveFolder(), $report->driveParent()]) : null;
        $changed = DB::transaction(function () use ($report, $data, $request) {
            $changed = $this->changeMachine($report, $data);
            $this->fill($report, $data, $request, $report->machine);

            return $changed;
        });
        if ($changed) {
            if ($oldFolder) {
                // The photos open from anywhere on Drive, so a problem here is only logged.
                rescue(fn () => GoogleDrive::moveTo($oldFolder[0], $report->report_no, $oldFolder[1], $report->driveParent()));
            }
            if ($was !== $report->report_no) {
                $request->session()->now('renumbered', $was.' is now '.$report->report_no.', because the machine type changed.');
            }
        }

        return $this->after($request, $report);
    }

    /** [client's machine?, machine id, type] the form asks for; a form without these fields leaves them as saved. */
    private function machineAsked(InspectionReport $report, array $data): array
    {
        if (! empty($data['client_machine'])) {
            return [true, null, $data['client_type']];
        }
        if (empty($data['machine_id']) || (int) $data['machine_id'] === $report->machine_id) {
            return [$report->client_machine, $report->machine_id, $report->machine_type];
        }
        $type = Machine::find($data['machine_id'])?->machine_type;

        return [false, (int) $data['machine_id'], Checklists::supports($type) ? $type : 'other'];
    }

    private function machineChanges(InspectionReport $report, array $data): bool
    {
        return $this->machineAsked($report, $data) !== [(bool) $report->client_machine, $report->machine_id, $report->machine_type];
    }

    /**
     * A draft put on the wrong machine, or wrongly on / off "Client's machine", is corrected here (zul 29 Dec, update-142).
     * It then counts as a new report for the machine. Another machine type also means another number (PM-B / PM-S / PM-AWP)
     * and another list of photos: the ones already added become additional photos, named after what they showed.
     */
    private function changeMachine(InspectionReport $report, array $data): bool
    {
        if (! $this->machineChanges($report, $data)) {
            return false;
        }
        [$client, $machineId, $type] = $this->machineAsked($report, $data);
        $old = $report->machine;
        PmPdi::deleted($report); // a PDI made from it was for the other machine; completing makes the right one
        $set = ['client_machine' => $client, 'machine_id' => $machineId, 'machine_type' => $type, 'power_type' => null, 'boom_type' => null,
            'completed_at' => null, 'pdf_file' => null, 'pdf_url' => null];
        if ($type !== $report->machine_type) {
            $set['report_no'] = InspectionReport::nextNumber($type);
            foreach ($report->photos()->where('slot', '!=', 'additional')->get() as $p) {
                [$group, $label] = Checklists::PHOTOS[$report->machine_type][$p->slot] ?? ['', 'Photo'];
                $p->update(['slot' => 'additional', 'title' => $p->title ?: trim($group === 'Others' ? $label : $group.' - '.$label, ' -')]);
            }
        }
        $report->update($set);
        $report->load('machine');
        $old?->syncHourmeter();

        return true;
    }

    /** Draft saved -> back to the form; Complete -> checks everything is filled, makes the PDF. */
    private function after(Request $request, InspectionReport $report)
    {
        if ($request->input('action') !== 'complete') {
            return redirect()->route('service.reports.edit', $report)->with('status', trim(session('renumbered').' '.$report->report_no.' saved as a draft. You can come back to it any time.'))
                ->with('to_photos', $request->input('action') === 'photos');
        }
        $missing = $this->missing($report->fresh());
        if ($missing) {
            return redirect()->route('service.reports.edit', $report)
                ->with('error', trim(session('renumbered').' Saved as a draft. To complete it, fill in: '.implode('; ', $missing).'.'));
        }
        // Reports from before update-77 (Glide, or completed earlier and reopened) are not added to timesheets afterwards.
        $first = $report->glide_row_id === null && $report->completed_at === null;
        $timesheet = $first || AutoEntries::known('report', $report->id);
        $report->update(['status' => 'completed', 'completed_at' => now(), 'updated_at' => now()]);
        $note = $this->makePdf($report);
        $report->load('machine');
        $sheets = $timesheet ? AutoEntries::report($report) : '';
        ['pdi' => $pdi, 'note' => $pdiNote] = PmPdi::completed($report, $first); // the PM also counts as the PDI (zul 29 Dec)
        // "EB12-45D Quarterly service is completed by Ali" (zul 20 Dec); the person who completed it gets the popup instead.
        Notify::send('report_completed', $report->machineName().' '.$report->workName().' is completed by '.($report->inspected_by_name ?: $request->user()->name),
            $report->report_no.collect([$report->customer, $report->site_location])->filter()->map(fn ($v) => ' · '.$v)->implode('').($pdi ? ' · PDI '.$pdi->report_no.' made with it' : ''),
            route('service.reports.show', $report), $request->user(), 'report-'.$report->id);

        return redirect()->route('service.reports.show', $report)->with('completed', $report->report_no)->with('completed_pdi', $pdi?->only('id', 'report_no'))->with('completed_note', $pdiNote)->with('status', trim(session('renumbered').' '.$sheets) ?: null)->with('error', $note);
    }

    private function validated(Request $request, ?InspectionReport $report): array
    {
        $rules = [
            'kind' => ['required', Rule::in(array_keys(InspectionReport::KINDS))],
            'report_date' => ['required', 'date'],
            'hourmeter' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'inspection_type' => ['nullable', 'string', 'max:255'],
            'customer' => ['nullable', 'string', 'max:255'],
            'site_location' => ['nullable', 'string', 'max:255'],
            'power_type' => ['nullable', Rule::in(['DC', 'RT', 'AC'])],
            'client_model' => ['nullable', 'string', 'max:255'],
            'client_serial_no' => ['nullable', 'string', 'max:255'],
            'mob_demob' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', Rule::in(['Claimable', 'Non-Claimable'])],
            'checks' => ['nullable', 'array'],
            'checks.*' => ['nullable', Rule::in(['Yes', 'No', 'N/A'])],
            'ans' => ['nullable', 'array'],
            'ans.*' => ['nullable', Rule::in(['pass', 'fail', 'na'])],
            'tire_type' => ['nullable', Rule::in(Checklists::TIRE_TYPES)],
            'battery_total' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'battery_cca' => ['nullable', 'string', 'max:50'],
            'battery' => ['nullable', 'array', 'max:24'],
            'battery.*' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'parts' => ['nullable', 'array'],
            'parts.*' => ['string', Rule::in(Checklists::PARTS)],
            'parts_other' => ['nullable', 'string', 'max:2000'],
            'damage_notes' => ['nullable', 'string', 'max:5000'],
            'remarks' => ['nullable', 'string', 'max:5000'],
            'inspected_by_name' => ['required', 'string', 'max:255'],
            ...ServiceController::helperRules(),
            'checked_by_name' => ['nullable', 'string', 'max:255'],
            'checked_by_date' => ['nullable', 'date'],
            'inspected_signature' => ['nullable', 'string', 'max:400000'],
            'checked_signature' => ['nullable', 'string', 'max:400000'],
        ];
        // A saved draft can be corrected too (update-142); a page opened before that sends neither field, and keeps the machine.
        $asked = ! $report || $request->hasAny(['client_machine', 'machine_id']);
        $client = $asked ? $request->boolean('client_machine') : $report->client_machine;
        if ($asked) {
            $same = $report?->machine_id && $request->integer('machine_id') === $report->machine_id; // may be cross rent or deleted by now
            $rules['client_machine'] = ['nullable', 'boolean'];
            $rules['machine_id'] = $client ? ['nullable'] : ['required', 'integer', ...($same ? [] : [Machine::existsRule()->where('ownership', 'own_fleet')])];
            $rules['client_type'] = $client ? ['required', Rule::in(array_keys(Checklists::POWER))] : ['nullable'];
        }
        if ($client) {
            $rules['client_model'] = ['required', 'string', 'max:255'];
            $rules['client_serial_no'] = ['required', 'string', 'max:255'];
            $rules['power_type'] = ['required', Rule::in(['DC', 'RT', 'AC'])];
        }
        $data = $request->validate($rules, ['machine_id.required' => 'Choose the machine, or tick Client\'s machine.', 'machine_id.exists' => 'Choose one of our own fleet machines. Cross rent machines have no PM reports.',
            'client_model.required' => 'Type the client\'s machine model.', 'client_serial_no.required' => 'Type the machine serial no.',
            'client_type.required' => 'Pick the machine type.', 'power_type.required' => 'Pick the power option.']);
        $type = $report ? $this->machineAsked($report, $data)[2] : ($client ? $data['client_type'] : Machine::find($data['machine_id'])?->machine_type);
        if (filled($data['power_type'] ?? null) && ! Checklists::power($type, $data['power_type'])) {
            throw \Illuminate\Validation\ValidationException::withMessages(['power_type' => 'That power option is not used on this machine type.']);
        }
        foreach (['inspected_signature', 'checked_signature'] as $sig) {
            $v = $data[$sig] ?? null;
            if ($v !== null && $v !== '' && $v !== 'clear' && ! preg_match('~^data:image/png;base64,[A-Za-z0-9+/=]+$~', $v)) {
                abort(422, 'Signature not readable.');
            }
        }

        return $data;
    }

    /** Writes the form into the report (details, general checks, checklist, batteries, parts). */
    private function fill(InspectionReport $report, array $data, Request $request, ?Machine $machine): void
    {
        $checks = collect(ServiceController::GENERAL_CHECKS)->mapWithKeys(fn ($c, $i) => [$c => $request->input("checks.$i")])->filter()->all();
        $sig = fn ($k, $old) => match ($data[$k] ?? null) { null, '' => $old, 'clear' => null, default => $data[$k] };
        if ($machine && ! $report->client_machine) {
            $data['power_type'] = $this->ownPower($report, $machine, $data['power_type'] ?? null);
        }
        $report->update([
            'kind' => $data['kind'], 'report_date' => $data['report_date'], 'hourmeter' => $report->hasHourmeter() ? ($data['hourmeter'] ?? null) : null,
            'job_id' => $machine ? $this->jobFor($machine->id, $data['report_date']) : null,
            'inspection_type' => $data['inspection_type'] ?? null, 'customer' => $report->client_machine ? ($data['customer'] ?? null) : $report->ownCustomer($machine), 'site_location' => $data['site_location'] ?? null,
            'power_type' => $data['power_type'] ?? null,
            // The PDF's boom type box (DC / RT) follows the power option.
            'boom_type' => $report->machine_type === 'boom_lift' ? (($data['power_type'] ?? null) ?: $machine?->boom_type) : null,
            'client_model' => $report->client_machine ? ($data['client_model'] ?? $report->client_model) : null,
            'client_serial_no' => $report->client_machine ? ($data['client_serial_no'] ?? $report->client_serial_no) : null,
            'mob_demob' => $report->hasMoveField() ? ($data['mob_demob'] ?? null) : $report->mob_demob, 'category' => $data['category'] ?? null, 'general_checks' => $checks ?: null,
            'damage_notes' => $data['damage_notes'] ?? null, 'remarks' => $data['remarks'] ?? null,
            'inspected_by_name' => $data['inspected_by_name'], 'helpers' => ServiceController::helperIds($request) ?: null,
            'checked_by_name' => $data['checked_by_name'] ?? null,
            'checked_by_date' => $data['checked_by_date'] ?? null,
            'inspected_signature_url' => $sig('inspected_signature', $report->inspected_signature_url),
            'checked_signature_url' => $sig('checked_signature', $report->checked_signature_url),
            'updated_at' => now(),
        ]);

        // Checklist: answers come keyed by item index per section so long item texts stay out of field names.
        DB::table('checklist_answers')->where('report_id', $report->id)->delete();
        $rows = [];
        foreach ($report->sections() as $section => $items) {
            foreach ($items as $it) {
                if ($it['type'] === 'tire') {
                    if (filled($data['tire_type'] ?? null)) {
                        $rows[] = ['report_id' => $report->id, 'section' => $section, 'item' => $it['key'], 'result' => null, 'value' => $data['tire_type']];
                    }

                    continue;
                }
                $a = $request->input("ans.$section-{$it['idx']}");
                if (in_array($a, ['pass', 'fail', 'na'], true)) {
                    $rows[] = ['report_id' => $report->id, 'section' => $section, 'item' => $it['key'], 'result' => $a, 'value' => null];
                }
            }
        }
        if (filled($data['battery_cca'] ?? null)) {
            $rows[] = ['report_id' => $report->id, 'section' => 'pre_operational', 'item' => Checklists::CCA_KEY, 'result' => null, 'value' => $data['battery_cca']];
        }
        if ($rows) {
            DB::table('checklist_answers')->insert($rows);
        }

        DB::table('battery_readings')->where('report_id', $report->id)->delete();
        $volts = [];
        if (($data['battery_total'] ?? null) !== null) {
            $volts[] = ['report_id' => $report->id, 'label' => 'Battery Total Voltage', 'voltage' => $data['battery_total']];
        }
        foreach (array_values($data['battery'] ?? []) as $i => $v) {
            if ($v !== null && $v !== '') {
                $volts[] = ['report_id' => $report->id, 'label' => 'Battery '.($i + 1), 'voltage' => $v];
            }
        }
        if ($volts) {
            DB::table('battery_readings')->insert($volts);
        }

        DB::table('parts_replaced')->where('report_id', $report->id)->delete();
        $parts = array_values(array_intersect(array_unique($data['parts'] ?? []), Checklists::parts($report->machine_type, $report->power())));
        foreach (array_filter(array_map('trim', preg_split('/\R/', (string) ($data['parts_other'] ?? '')))) as $p) {
            $parts[] = 'Others: '.$p;
        }
        if ($parts) {
            DB::table('parts_replaced')->insert(array_map(fn ($p) => ['report_id' => $report->id, 'part_name' => mb_substr($p, 0, 255)], $parts));
        }

        $machine?->syncHourmeter();
    }

    /** What still has to be filled before the report can be completed. */
    private function missing(InspectionReport $report): array
    {
        $m = [];
        if ($report->kind === 'pm' && blank($report->inspection_type)) {
            $m[] = 'PM interval';
        }
        if ($report->hasHourmeter() && $report->hourmeter === null) {
            $m[] = 'hourmeter';
        }
        if (! $report->power()) {
            $m[] = 'power option ('.implode(' / ', Checklists::POWER[$report->machine_type] ?? []).')';
        }
        $general = count(array_filter((array) $report->general_checks));
        if ($general < count(ServiceController::GENERAL_CHECKS)) {
            $m[] = (count(ServiceController::GENERAL_CHECKS) - $general).' general check(s)';
        }
        $answers = $report->answers();
        foreach ($report->sections() as $section => $items) {
            $left = collect($items)->filter(fn ($it) => ! isset($answers[$section][$it['key']]))->count();
            if ($left) {
                $m[] = $left.' '.strtolower(Checklists::SECTIONS[$section]).' item(s)';
            }
        }
        if (blank($report->inspected_signature_url)) {
            $m[] = 'inspector\'s signature';
        }

        return $m;
    }

    /** Makes the PDF, keeps it under storage and (when connected) on Drive. Returns a note when Drive failed. */
    private function makePdf(InspectionReport $report): ?string
    {
        $bytes = ReportPdf::render($report);
        $file = 'reports/'.$report->report_no.'.pdf';
        Storage::disk('local')->put($file, $bytes);
        $report->update(['pdf_file' => $file, 'pdf_url' => route('service.reports.pdf', $report)]);
        if (! GoogleDrive::connected() || (! $report->machine && ! $report->client_machine)) {
            return null;
        }
        $e = ServerFiles::trySend('report', $report->id);

        return $e ? 'The PDF is saved in the app, but Google Drive did not take it now ('.$e->getMessage().'). The app tries again every day.' : null;
    }

    /**
     * The PDF, served by the app so nobody needs their own Google Drive access: the stored copy, or made now
     * (drafts get a fresh preview each time). Reports from Glide have no stored copy: their original PDF opens
     * on Drive, where those files are already shared by link; those without one get it made from their answers each time.
     */
    public function pdf(Request $request, InspectionReport $report)
    {
        abort_if($report->deleted_at, 404);
        abort_if($report->isDraft() && ! Access::allows($request->user(), 'service'), 403);
        if (! $report->isDraft() && $report->glide_row_id && ! $report->pdf_file && GoogleDrive::idFrom($report->pdf_url)) {
            return redirect()->away($report->pdf_url);
        }
        abort_unless(Checklists::supports($report->machine_type), 404);
        $bytes = match (true) {
            $report->isDraft() || ! $report->pdf_file => null,
            Storage::disk('local')->exists($report->pdf_file) => Storage::disk('local')->get($report->pdf_file),
            default => $this->driveCopy($report),
        } ?? ReportPdf::render($report);

        return response($bytes, 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$report->report_no.($report->isDraft() ? ' (draft)' : '').'.pdf"']);
    }

    /** The PDF from Drive when the server's copy is gone, put back on the server; null when Drive does not have it either. */
    private function driveCopy(InspectionReport $report): ?string
    {
        $id = GoogleDrive::idFrom($report->pdf_url);
        if (! $id || ! GoogleDrive::connected()) {
            return null;
        }
        try {
            $bytes = GoogleDrive::content($id);
            Storage::disk('local')->put($report->pdf_file, $bytes);

            return $bytes;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /** Admins and Service Supervisors (gate reopen-reports): back to draft so it can be corrected; the PDF is made again on completion. */
    public function reopen(InspectionReport $report)
    {
        abort_if($report->deleted_at || $report->isDraft() || $report->combined_pm_id || ! Checklists::supports($report->machine_type), 404);
        $report->update(['status' => 'draft', 'updated_at' => now()]);
        PmPdi::reopened($report);

        return redirect()->route('service.reports.edit', $report)->with('status', $report->report_no.' is a draft again.');
    }

    /** Drafts only, by whoever can edit service: removes the report and its photos. */
    public function destroy(InspectionReport $report)
    {
        abort_unless($report->isDraft() && ! $report->deleted_at && ! $report->combined_pm_id, 403);
        $report->update(['deleted_at' => now()]);
        PmPdi::deleted($report);
        $report->machine?->syncHourmeter();

        return redirect()->route('service.reports', ['kind' => $report->kind, 'status' => 'draft'])->with('status', $report->report_no.' (draft) deleted.');
    }

    // ---------------------------------------------------------------- Photos (one per slot, plus additional photos)

    public function uploadPhoto(Request $request, InspectionReport $report)
    {
        abort_unless($report->isDraft() && ! $report->deleted_at && ! $report->combined_pm_id, 403);
        $data = $this->validatePhoto($request, [
            'slot' => ['required', Rule::in(array_merge(array_keys(Checklists::PHOTOS[$report->machine_type] ?? []), ['additional']))],
            'title' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);
        $id = $this->photoToDrive($request, $report->report_no.' - '.$data['slot'], fn () => $report->driveFolder());
        if (! is_string($id)) {
            return $id;
        }
        if ($data['slot'] !== 'additional') {
            $report->photos()->where('slot', $data['slot'])->get()->each(fn ($p) => $this->dropPhoto($p));
        }
        $photo = Photo::create(['report_id' => $report->id, 'slot' => $data['slot'], 'title' => $data['title'] ?? null,
            'description' => $data['description'] ?? null, 'drive_file_id' => $id]);

        return response()->json(['id' => $photo->id, 'url' => $photo->url(), 'delete' => route('service.reports.photos.destroy', [$report, $photo])]);
    }

    public function deletePhoto(InspectionReport $report, Photo $photo)
    {
        abort_unless($report->isDraft() && $photo->report_id === $report->id, 403);
        $this->dropPhoto($photo);

        return request()->expectsJson() ? response()->json(['ok' => true]) : back()->with('status', 'Photo removed.');
    }

    // ---------------------------------------------------------------- helpers

    private function jobFor(int $machineId, $at): ?int
    {
        $day = \Carbon\Carbon::parse($at)->toDateString();

        return RentalJob::live()->where('machine_id', $machineId)->where('status', 'confirmed')
            ->where('start_date', '<=', $day)->where('end_date', '>=', $day)->orderByDesc('start_date')->value('id');
    }

    /** machine id => [site] of its rental today, to prefill the report. */
    private function currentJobs(): array
    {
        return RentalJob::onRentNow()->orderBy('end_date')->get()
            ->mapWithKeys(fn ($j) => [$j->machine_id => ['site' => $j->site_name ?? '']])->all();
    }
}
