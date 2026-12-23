<?php

namespace App\Http\Controllers;

use App\Billing\Billing;
use App\Models\InvoiceLine;
use App\Models\MmhePaperwork;
use App\Models\RentalJob;
use App\Support\Access;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Rental jobs tagged MMHE and the paperwork steps each must finish before its invoice (update-74). */
class MmheController extends Controller
{
    public const TABS = ['open' => 'In progress', 'completed' => 'Completed'];

    /**
     * In progress: steps still to do, or all done with an invoice still to issue. Jobs stay here after DEMOB
     * until then. Completed: the rest.
     */
    public function index(Request $request)
    {
        Billing::syncAllOncePerDay();
        $tab = array_key_exists($request->query('tab'), self::TABS) ? $request->query('tab') : 'open';
        $q = trim((string) $request->query('q'));

        $jobs = RentalJob::live()->with(['machine', 'client', 'mmhePaperwork'])->where('mmhe', true)->where('status', '!=', 'cancelled')
            ->orderByDesc('start_date')->orderByDesc('id')->get();
        $toInvoice = InvoiceLine::atStage('to_be_invoiced')->whereIn('job_id', $jobs->pluck('id'))->distinct()->pluck('job_id')->flip();
        if ($q !== '') {
            $jobs = $jobs->filter(function ($j) use ($q) {
                $p = $j->mmheSteps();

                return Str::contains(implode("\n", [$j->mmhe_project, $j->machine?->unit_id, $j->machine?->model, $j->client?->name, $j->number(),
                    $p->so_no, $p->issue_note_no, $p->soc_wdr_no, $p->cpc_id]), $q, true);
            });
        }
        $lists = $jobs->groupBy(fn ($j) => $j->mmheSteps()->complete() && ! $toInvoice->has($j->id) ? 'completed' : 'open');
        $counts = collect(self::TABS)->map(fn ($l, $k) => $lists->get($k)?->count() ?? 0);
        $jobs = $lists->get($tab, collect());
        // Newest rental first, until a column header is clicked. Client sorts by client, then project.
        $by = self::sorts()[(string) $request->query('sort')] ?? null;
        if ($by) {
            $jobs = $jobs->sortBy($by, SORT_NATURAL | SORT_FLAG_CASE, $request->query('dir') === 'desc');
        }

        return view('mmhe.index', compact('tab', 'q', 'counts', 'jobs', 'toInvoice'));
    }

    /** @return array<string, \Closure> sortable columns of the list */
    private static function sorts(): array
    {
        return [
            'unit' => fn ($j) => (string) $j->machine?->unit_id,
            'client' => fn ($j) => $j->client?->name.' '.$j->mmhe_project,
            'period' => fn ($j) => $j->start_date->toDateString(),
            'steps' => fn ($j) => (string) $j->mmheSteps()->doneCount(),
        ];
    }

    public function show(Request $request, RentalJob $job)
    {
        abort_if($job->deleted_at || ! $job->mmhe, 404);

        return view('mmhe.show', [
            'job' => $job->load('machine', 'client'), 'steps' => $job->mmheSteps(),
            'canEdit' => Access::allows($request->user(), 'rental|accounts', 'edit'),
            'toInvoice' => InvoiceLine::atStage('to_be_invoiced')->where('job_id', $job->id)->exists(),
            'canInvoice' => Access::allows($request->user(), 'accounts'),
        ]);
    }

    public function update(Request $request, RentalJob $job)
    {
        abort_if($job->deleted_at || ! $job->mmhe, 404);
        $rules = ['seen' => ['nullable', 'string', 'max:30']];
        foreach (MmhePaperwork::STEPS as $key => [, $noField]) {
            $rules[$key] = ['nullable', 'boolean'];
            if ($noField) {
                $rules[$noField] = ['nullable', 'string', 'max:255'];
            }
        }
        $data = $request->validate($rules);
        $steps = $job->mmheSteps();
        if (($data['seen'] ?? '') !== (string) $steps->updated_at?->format('Y-m-d H:i:s')) {
            return redirect()->route('mmhe.show', $job)->with('error', 'Someone else updated these steps while you had them open. Here is the latest; please enter your change again.');
        }

        $values = [];
        $waiting = null; // The first step left unticked: nothing after it can be ticked.
        foreach (MmhePaperwork::STEPS as $key => [$name, $noField]) {
            $values[$key] = $request->boolean($key);
            if (! $values[$key]) {
                $waiting ??= $name;

                continue; // The number typed before stays saved, ready for when the step is ticked again.
            }
            if ($waiting) {
                throw ValidationException::withMessages([$key => $name.' comes after '.$waiting.'. Tick '.$waiting.' first.']);
            }
            if ($noField) {
                $values[$noField] = $data[$noField] ?? null;
            }
        }
        $steps->fill($values + ['updated_by' => $request->user()->name, 'updated_at' => now()])->save();

        return redirect()->route('mmhe.show', $job)->with('status', $steps->complete() ? 'All MMHE steps are done.' : 'Steps saved. Next: '.$steps->nextStep().'.');
    }
}
