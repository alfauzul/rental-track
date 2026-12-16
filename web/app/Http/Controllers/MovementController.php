<?php

namespace App\Http\Controllers;

use App\Models\Driver;
use App\Models\Movement;
use App\Models\RentalJob;
use App\Models\Vehicle;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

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
        $movement->load('job.client', 'machine');

        return view('moves.done', [
            'm' => $movement,
            'drivers' => Driver::whereNull('deleted_at')->orderBy('name')->get(),
            'vehicles' => Vehicle::whereNull('deleted_at')->orderBy('plate_no')->get(),
        ]);
    }

    public function update(Request $request, Movement $movement)
    {
        abort_if($movement->deleted_at, 404);
        $data = $request->validate([
            'done_at' => ['required', 'date', 'before_or_equal:'.now()->addDay()->toDateString()],
            'hourmeter' => ['required', 'numeric', 'min:0', 'max:999999'],
            'transport' => ['required', Rule::in(array_keys(RentalJob::TRANSPORT))],
            'driver_id' => ['nullable', 'required_if:transport,delivery', Rule::exists('drivers', 'id')],
            'vehicle_id' => ['nullable', Rule::exists('vehicles', 'id')],
        ], [
            'driver_id.required_if' => 'Pick the driver for a delivery.',
            'hourmeter.required' => 'Enter the hourmeter reading.',
        ]);

        DB::transaction(function () use ($movement, $data, $request) {
            $movement->update($data + ['status' => 'done', 'done_by' => $request->user()->name]);
            $machine = $movement->machine;
            if ($machine && $data['hourmeter'] >= (float) $machine->current_hourmeter) {
                $machine->update(['current_hourmeter' => $data['hourmeter']]);
            }
            if ($movement->job && in_array($movement->kind, ['mob', 'demob'], true)) {
                $movement->job->update([$movement->kind.'_date' => substr($data['done_at'], 0, 10), 'updated_by' => $request->user()->name]);
            }
        });

        return redirect()->route($movement->kind, ['tab' => 'done'])
            ->with('status', Movement::KINDS[$movement->kind].' for '.$movement->machine?->unit_id.' marked done.');
    }
}
