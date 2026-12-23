<?php

namespace App\Http\Controllers;

use App\Models\Machine;
use App\Models\RentalJob;
use App\Support\Availability;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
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

        // Rental ready today, the same status as on the Fleet page.
        $ready = $request->boolean('ready');
        $today = CarbonImmutable::today();

        $rows = self::rows($from, $to, $model, $type, $q, $owner, null, $ready ? [$today, $today] : null);
        $fullyBooked = 0;
        if ($free) {
            [$full, $rows] = $rows->partition(fn ($r) => self::fullyBooked($r->jobs, $from, $to));
            $rows = $rows->values();
            $fullyBooked = $full->count();
        }

        return view('schedule.index', [
            'from' => $from, 'to' => $to, 'weeks' => $weeks, 'model' => $model, 'type' => $type, 'q' => $q, 'free' => $free, 'fullyBooked' => $fullyBooked, 'ready' => $ready, 'owner' => $owner,
            'models' => Availability::models(), 'rows' => $rows,
        ]);
    }

    /**
     * One row per machine: its rentals in the window, open workshop task, PM due date.
     * With $readyFor ([start, end]) only the machines that are Rental ready for that period (Availability::check).
     */
    public static function rows(CarbonImmutable $from, CarbonImmutable $to, ?string $model, ?string $type = null, ?string $q = null, ?string $owner = null, ?string $category = null, ?array $readyFor = null)
    {
        $machines = Machine::rentable()->with('serviceDue')
            ->when($model, fn ($w) => $w->where('model', $model))
            ->when($category, fn ($w) => $w->where('category', $category))
            ->when($owner, fn ($w) => $w->where('ownership', $owner))
            ->when($type, fn ($w) => $w->where('machine_type', $type))
            ->when($q, fn ($w) => $w->where('unit_id', 'like', '%'.$q.'%'))
            ->orderBy('model')->orderBy('unit_id')->get();
        if ($readyFor) {
            $readyIds = Availability::check($readyFor[0], $readyFor[1], $model, null, $owner, $category)
                ->where('state', 'ready')->map(fn ($r) => $r->machine->id)->flip();
            $machines = $machines->filter(fn (Machine $m) => $readyIds->has($m->id))->values();
        }
        $ids = $machines->pluck('id');

        $jobs = RentalJob::live()->with('client')->whereIn('status', ['confirmed', 'tentative'])->whereIn('machine_id', $ids)
            ->where('start_date', '<=', $to->toDateString())->where('end_date', '>=', $from->toDateString())
            ->orderBy('start_date')->get()->groupBy('machine_id');
        $openService = DB::table('service_tasks')->whereIn('machine_id', $ids)->whereNull('deleted_at')->where('done', false)
            ->pluck('machine_id')->flip();

        return $machines->map(fn (Machine $m) => (object) [
            'machine' => $m,
            'jobs' => $jobs->get($m->id, collect()),
            'service' => $openService->has($m->id),
            'pmDue' => $m->serviceDue?->next_pm_due ? CarbonImmutable::parse($m->serviceDue->next_pm_due) : null,
        ]);
    }

    /** No free day left between today (or the start of the window, if later) and the end of the window. */
    private static function fullyBooked(Collection $jobs, CarbonImmutable $from, CarbonImmutable $to): bool
    {
        // The first day not covered yet; days already gone cannot be booked, so they do not count as free.
        $next = $to->lt(CarbonImmutable::today()) ? $from : $from->max(CarbonImmutable::today());
        foreach ($jobs->where('status', 'confirmed')->sortBy('start_date') as $j) {
            if (CarbonImmutable::parse($j->start_date)->startOfDay()->gt($next)) {
                return false;
            }
            $next = $next->max(CarbonImmutable::parse($j->end_date)->startOfDay()->addDay());
        }

        return $next->gt($to);
    }
}
