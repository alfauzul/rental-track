<?php

namespace App\Http\Controllers;

use App\Support\Notify;
use App\Models\Driver;
use App\Models\JobRemark;
use App\Models\Movement;
use App\Models\RentalJob;
use App\Models\Vehicle;
use App\Support\Depots;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** MOB and DEMOB: what is going out or coming back, and marking it done with the hourmeter. */
class MovementController extends Controller
{
    public const TABS = ['today' => 'Today', 'upcoming' => 'Upcoming', 'done' => 'Done'];

    private const LATE_DAYS = 30;

    public function index(Request $request, string $kind)
    {
        $tab = array_key_exists($request->query('tab'), self::TABS) ? $request->query('tab') : 'today';
        $today = today()->toDateString();
        // Planned ones older than this were never closed in Glide; they are history, not work to do.
        $from = today()->subDays(self::LATE_DAYS)->toDateString();
        $base = fn () => Movement::live()->where('kind', $kind)->with(['job.client', 'machine', 'driver', 'vehicle']);

        $items = match ($tab) {
            // Today also lists earlier ones not yet marked done, so nothing slips.
            'today' => $base()->where('status', 'planned')->whereBetween('planned_date', [$from, $today])->orderBy('planned_date')->get(),
            'upcoming' => $base()->where('status', 'planned')->where('planned_date', '>', $today)->orderBy('planned_date')->get(),
            'done' => $base()->where('status', 'done')->orderByDesc(DB::raw('COALESCE(done_at, planned_date)'))->limit(50)->get(),
        };
        $counts = [
            'today' => Movement::live()->where('kind', $kind)->where('status', 'planned')->whereBetween('planned_date', [$from, $today])->count(),
            'upcoming' => Movement::live()->where('kind', $kind)->where('status', 'planned')->where('planned_date', '>', $today)->count(),
        ];

        return view('moves.index', ['kind' => $kind, 'title' => Movement::KINDS[$kind], 'tab' => $tab, 'items' => $items, 'counts' => $counts]);
    }

    public function edit(Movement $movement)
    {
        abort_if($movement->deleted_at, 404);
        $movement->load('job.client', 'machine', 'driver', 'vehicle');

        return view('moves.done', ['m' => $movement, 'depots' => Depots::asked($movement) ? Depots::names() : null, 'planned' => Depots::idOf($movement->to_location)]);
    }

    /** Marking done asks when it happened, the hourmeter and, for a DEMOB of our own machine, the depot the machine goes to; the transporter has its own page. */
    public function update(Request $request, Movement $movement)
    {
        abort_if($movement->deleted_at, 404);
        $depots = Depots::asked($movement) ? Depots::names() : null;
        $data = $request->validate([
            ...($depots ? ['depot' => ['required', Rule::in($depots->keys()->all())]] : []),
            'done_at' => ['required', 'date', 'before_or_equal:'.now()->addDay()->toDateString()],
            'hourmeter' => ['required', 'numeric', 'min:0', 'max:999999'],
        ], [
            'hourmeter.required' => 'Enter the hourmeter reading.',
            'depot.*' => 'Choose the depot the machine goes to.',
        ]);
        $depotId = $depots ? (int) $data['depot'] : null;
        unset($data['depot']);
        if ($depotId) {
            $data['to_location'] = $depots->get($depotId);
        }

        $wasDone = $movement->status === 'done';
        DB::transaction(function () use ($movement, $data, $request, $depotId) {
            $movement->update($data + ['status' => 'done', 'done_by' => $request->user()->name]);
            if ($depotId) {
                Depots::arrived($movement, $depotId);
            }
            $movement->machine?->syncHourmeter();
            if ($movement->job && in_array($movement->kind, ['mob', 'demob'], true)) {
                $movement->job->update([$movement->kind.'_date' => substr($data['done_at'], 0, 10), 'updated_by' => $request->user()->name]);
            }
        });

        if (! $wasDone && in_array($movement->kind, ['mob', 'demob'], true)) {
            $job = $movement->job?->loadMissing('client');
            Notify::send($movement->kind.'_done', ($movement->machine?->unit_id ?? 'A machine').' '.($movement->kind === 'mob' ? 'mobilized' : 'demobilized').' by '.$request->user()->name,
                trim(($job ? $job->number().' · '.($job->client->name ?? '') : '').($job?->site_name ? ' · '.$job->site_name : ''), ' ·'),
                $job ? route('rental.show', $job) : route($movement->kind, ['tab' => 'done']), $request->user());
        }

        return redirect()->route($movement->kind, ['tab' => 'done'])
            ->with('status', Movement::KINDS[$movement->kind].' for '.$movement->machine?->unit_id.' marked done.')
            ->with('undo', $movement->id);
    }

    public function transport(Movement $movement)
    {
        abort_if($movement->deleted_at, 404);
        $movement->load('job.client', 'machine', 'driver', 'vehicle');

        return view('moves.transport', [
            'm' => $movement,
            // Our own machines: pick a depot. Cross rent machines have no depot: type the place.
            'depots' => $movement->machine?->ownership === 'own_fleet' ? Depots::names() : null,
            'place' => Depots::column($movement) ? Depots::place($movement) : null,
            'drivers' => Driver::whereNull('deleted_at')->orderBy('name')->get(),
            'vehicles' => Vehicle::whereNull('deleted_at')->orderBy('plate_no')->get(),
        ]);
    }

    /**
     * Save the transporter: who moves it (us or the client), and for a delivery the driver and
     * vehicle. Each is picked from the Driver / Vehicle lists, or typed in when it isn't there.
     * Also where a MOB is collected from, or a DEMOB is delivered to (update-145). On a DEMOB already
     * done, another depot moves the machine there, as Mark done does.
     */
    public function transportUpdate(Request $request, Movement $movement)
    {
        abort_if($movement->deleted_at, 404);
        $data = $request->validate([
            'transport' => ['required', Rule::in(array_keys(RentalJob::TRANSPORT))],
            'driver' => ['nullable', 'string', 'max:255'],
            'vehicle' => ['nullable', 'string', 'max:255'],
            'place' => ['nullable', 'string', 'max:255'],
        ]);
        $column = Depots::column($movement);
        $was = $column ? $movement->{$column} : null;
        $place = trim((string) ($data['place'] ?? '')) ?: null;
        $own = $movement->machine?->ownership === 'own_fleet';
        if ($own && $place && $place !== $was && ! Depots::names()->contains($place)) {
            throw ValidationException::withMessages(['place' => 'That depot was removed. Pick another one.']);
        }
        // A form opened before this update has no such field, and a done DEMOB of ours always has a depot: both keep what is saved.
        $keep = ! $request->has('place') || (! $place && $movement->status === 'done' && Depots::asked($movement));
        $places = $column && ! $keep && $place !== $was ? [$column => $place] : [];
        $driver = trim((string) ($data['driver'] ?? ''));
        $vehicle = trim((string) ($data['vehicle'] ?? ''));
        $knownDriver = $driver === '' ? null : Driver::whereNull('deleted_at')->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($driver)])->first();
        $plate = fn (string $v) => strtoupper(preg_replace('/\s+/', '', $v));
        $knownVehicle = $vehicle === '' ? null : Vehicle::whereNull('deleted_at')->whereRaw("UPPER(REPLACE(plate_no, ' ', '')) = ?", [$plate($vehicle)])->first();

        $movement->update([
            'transport' => $data['transport'],
            'driver_id' => $knownDriver?->id,
            'driver_name' => $knownDriver ? null : ($driver ?: null),
            'vehicle_id' => $knownVehicle?->id,
            'vehicle_no' => $knownVehicle ? null : ($vehicle ?: null),
        ] + $places);
        if ($places && $movement->status === 'done' && Depots::asked($movement)) {
            Depots::arrived($movement, Depots::idOf($place));
        }

        $label = Movement::KINDS[$movement->kind] ?? 'Move';

        return redirect($movement->job ? route('rental.show', $movement->job) : route($movement->kind))
            ->with('status', 'Transporter for '.$label.' saved.');
    }

    /**
     * Undo a MOB/DEMOB marked done by mistake: it goes back to planned, the job date goes back
     * to the planned date, and the machine hourmeter goes back to the most recent reading left.
     * A remark on the job records who undid it.
     */
    public function undo(Request $request, Movement $movement)
    {
        abort_if($movement->deleted_at || $movement->status !== 'done', 404);
        if (! $movement->canUndo()) {
            return back()->with('error', 'Only MOB/DEMOB done in the last '.Movement::UNDO_DAYS.' days can be undone.');
        }
        $label = Movement::KINDS[$movement->kind] ?? strtoupper($movement->kind);

        DB::transaction(function () use ($movement, $request, $label) {
            $was = $movement->done_at?->format('j M Y').($movement->hourmeter !== null ? ', '.number_format($movement->hourmeter, 1).' h' : '');
            if ($movement->job && in_array($movement->kind, ['mob', 'demob'], true)) {
                $movement->job->update([$movement->kind.'_date' => $movement->planned_date, 'updated_by' => $request->user()->name]);
                JobRemark::create([
                    'job_id' => $movement->job_id, 'author' => $request->user()->name, 'created_at' => now(),
                    'body' => "{$label} done ({$was}) was undone.",
                ]);
            }
            $movement->update(['status' => 'planned', 'done_at' => null, 'done_by' => null, 'hourmeter' => null] + ($movement->kind === 'demob' ? ['to_location' => null] : []));
            $movement->machine?->syncHourmeter();
        });

        // Back out on this job: say so when the machine was given to another job in the meantime.
        $job = $movement->kind === 'demob' && $movement->job?->status === 'confirmed' ? $movement->job : null;
        $other = $job ? RentalJob::holding(max($job->start_date, today()), max($job->end_date, today()))->with('client')->where('machine_id', $movement->machine_id)->where('id', '!=', $job->id)->orderBy('start_date')->first() : null;

        return back()->with('status', $label.' for '.$movement->machine?->unit_id.' is back to planned.'
            .($other ? ' Check the bookings: the machine is also booked from '.$other->start_date->format('j M').' to '.$other->end_date->format('j M Y').' ('.($other->client->name ?? 'another job').', '.$other->number().').' : ''));
    }
}
