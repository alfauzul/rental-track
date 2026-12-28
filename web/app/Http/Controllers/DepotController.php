<?php

namespace App\Http\Controllers;

use App\Hr\Hr;
use App\Models\Machine;
use App\Support\Availability;
use App\Support\Depots;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** The depot list in Settings (admins), and Fleet > Set depots, where the machines in our yards get their depot (update-115). */
class DepotController extends Controller
{
    public function index()
    {
        return view('settings.depots', ['depots' => Depots::names(), 'counts' => Depots::counts($this->rented())]);
    }

    public function store(Request $request)
    {
        $request->merge(['name' => trim(preg_replace('/\s+/u', ' ', (string) $request->input('name')))]);
        $data = $request->validate(['name' => ['required', 'string', 'max:80', Rule::unique('depots', 'name')]],
            ['name.required' => 'Type the name of the depot.', 'name.max' => 'Use at most 80 characters.', 'name.unique' => 'This depot is already in the list.']);
        DB::table('depots')->insert($data);
        Hr::audit((int) $request->user()->id, 'depot_added', 'settings', null, $data['name']);

        return redirect()->route('settings.depots')->with('status', $data['name'].' added.');
    }

    public function destroy(Request $request, int $depot)
    {
        $name = Depots::names()->get($depot);
        if ($name === null) { // already gone = nothing to do
            return redirect()->route('settings.depots');
        }
        if (Depots::names()->count() === 1) {
            return redirect()->route('settings.depots')->with('error', 'Keep at least one depot: a DEMOB needs a depot to go to.');
        }
        if ($n = Depots::counts($this->rented())->get($depot)) {
            return redirect()->route('settings.depots')->with('error', $name.' still has '.$n.($n === 1 ? ' machine' : ' machines').'. Move '.($n === 1 ? 'it' : 'them').' to another depot first.');
        }
        DB::transaction(function () use ($depot) {
            // What is left are machines on rental that were last in this depot; their next DEMOB says where they go.
            Machine::where('depot_id', $depot)->update(['depot_id' => null]);
            DB::table('depots')->where('id', $depot)->delete();
        });
        Hr::audit((int) $request->user()->id, 'depot_removed', 'settings', null, $name);

        return redirect()->route('settings.depots')->with('status', $name.' removed.');
    }

    /** Machines not on rental, inactive ones included, each with its depot to correct. */
    public function machines(Request $request)
    {
        $depots = Depots::names();
        $depot = $request->query('depot');
        $depot = $depot === 'none' || $depots->has($depot) ? (string) $depot : null;
        $owner = array_key_exists((string) $request->query('owner'), Availability::OWNERS) ? $request->query('owner') : null;
        $today = CarbonImmutable::today();
        $states = Availability::check($today, $today, null)->pluck('state', 'machine.id');

        return view('fleet.depots', [
            'depots' => $depots, 'depot' => $depot, 'owner' => $owner, 'states' => $states,
            'machines' => Machine::whereNotIn('id', $states->filter(fn ($s) => $s === 'rented')->keys())
                ->when($owner, fn ($q) => $q->where('ownership', $owner))
                ->when($depot === 'none', fn ($q) => $q->whereNull('depot_id'))
                ->when($depot && $depot !== 'none', fn ($q) => $q->where('depot_id', $depot))
                ->orderBy('unit_id')->get(),
        ]);
    }

    public function saveMachines(Request $request)
    {
        $id = ['nullable', 'integer', Rule::exists('depots', 'id')];
        $data = $request->validate(['depot' => ['array'], 'depot.*' => $id, 'was' => ['array'], 'was.*' => ['nullable', 'integer']],
            ['depot.*' => 'That depot was removed. Pick another one.']);
        $changed = 0;
        foreach ($data['depot'] ?? [] as $machine => $to) {
            // Only what was changed on the page: a DEMOB may have moved another machine since it was opened.
            if ((int) $to !== (int) ($data['was'][$machine] ?? 0)) {
                $changed += Machine::whereKey((int) $machine)->update(['depot_id' => $to ?: null]);
            }
        }

        return redirect()->route('fleet.depots', array_filter($request->only('owner'), 'is_string'))
            ->with('status', $changed ? 'Depot saved for '.$changed.($changed === 1 ? ' machine.' : ' machines.') : 'Nothing was changed.');
    }

    /** @return Collection<int, int> */
    private function rented(): Collection
    {
        $today = CarbonImmutable::today();

        return Availability::check($today, $today, null)->where('state', 'rented')->pluck('machine.id');
    }
}
