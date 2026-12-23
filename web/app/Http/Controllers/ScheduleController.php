<?php

namespace App\Http\Controllers;

use App\Models\Machine;
use App\Models\RentalJob;
use App\Support\Availability;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Machine schedule: one row per machine, one column per day, a bar for each rental. */
class ScheduleController extends Controller
{
    public const WEEKS = [4, 8, 12];

    public const TYPES = ['boom_lift' => 'Boom lift', 'scissor_lift' => 'Scissor lift', 'awp' => 'AWP (mast lift)', 'other' => 'Other'];

    public function index(Request $request)
    {
        $from = rescue(fn () => $request->filled('from') ? CarbonImmutable::parse($request->query('from')) : null, null, false)
            ?? CarbonImmutable::today()->subDays(7);
        $from = $from->startOfWeek(CarbonImmutable::MONDAY);
        $weeks = in_array((int) $request->query('weeks'), self::WEEKS, true) ? (int) $request->query('weeks') : 8;
        $to = $from->addWeeks($weeks)->subDay();
        $model = trim((string) $request->query('model', '')) ?: null;
        $type = array_key_exists($request->query('type'), self::TYPES) ? $request->query('type') : null;
        $q = trim((string) $request->query('q', '')) ?: null;
        $free = $request->boolean('free');
        $owner = Availability::owner($request->query('owner'));

        $rows = self::rows($from, $to, $model, $type, $q, $free, $owner);

        return view('schedule.index', [
            'from' => $from, 'to' => $to, 'weeks' => $weeks, 'model' => $model, 'type' => $type, 'q' => $q, 'free' => $free, 'owner' => $owner,
            'models' => Availability::models(), 'rows' => $rows,
        ]);
    }

    /** One row per machine: its rentals in the window, open workshop task, PM due date. */
    public static function rows(CarbonImmutable $from, CarbonImmutable $to, ?string $model, ?string $type = null, ?string $q = null, bool $free = false, ?string $owner = null, ?string $category = null)
    {
        $machines = Machine::rentable()->with('serviceDue')
            ->when($model, fn ($w) => $w->where('model', $model))
            ->when($category, fn ($w) => $w->where('category', $category))
            ->when($owner, fn ($w) => $w->where('ownership', $owner))
            ->when($type, fn ($w) => $w->where('machine_type', $type))
            ->when($q, fn ($w) => $w->where('unit_id', 'like', '%'.$q.'%'))
            ->orderBy('model')->orderBy('unit_id')->get();
        $ids = $machines->pluck('id');

        $jobs = RentalJob::live()->with('client')->whereIn('status', ['confirmed', 'tentative'])->whereIn('machine_id', $ids)
            ->where('start_date', '<=', $to->toDateString())->where('end_date', '>=', $from->toDateString())
            ->orderBy('start_date')->get()->groupBy('machine_id');
        $openService = DB::table('service_tasks')->whereIn('machine_id', $ids)->whereNull('deleted_at')->where('done', false)
            ->pluck('machine_id')->flip();

        $rows = $machines->map(fn (Machine $m) => (object) [
            'machine' => $m,
            'jobs' => $jobs->get($m->id, collect()),
            'service' => $openService->has($m->id),
            'pmDue' => $m->serviceDue?->next_pm_due ? CarbonImmutable::parse($m->serviceDue->next_pm_due) : null,
        ]);
        if ($free) {
            // Only machines with at least one free day in the window.
            $days = $from->diffInDays($to) + 1;
            $rows = $rows->filter(function ($r) use ($from, $to, $days) {
                $busy = 0;
                foreach ($r->jobs->where('status', 'confirmed') as $j) {
                    $s = CarbonImmutable::parse($j->start_date)->max($from);
                    $e = CarbonImmutable::parse($j->end_date)->min($to);
                    $busy += $s->diffInDays($e) + 1;
                }

                return $busy < $days;
            })->values();
        }

        return $rows;
    }
}
