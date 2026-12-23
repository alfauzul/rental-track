<?php

namespace App\Support;

use App\Models\Machine;
use App\Models\RentalJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Which machines can take a new rental for a period: rental ready first, then in service
 * (open workshop task, or between DEMOB and a fresh PDI: see Readiness), then on rental (booked on a confirmed job in the period),
 * each with the bookings that block it and the day it is free again.
 */
class Availability
{
    public const STATES = ['ready' => 'Rental ready', 'service' => 'In service', 'rented' => 'On rental'];

    public const OWNERS = ['own_fleet' => 'Own fleet', 'cross_rent' => 'Cross rent'];

    /** Own fleet (default) or cross rent, from ?owner=. */
    public static function owner(?string $value): string
    {
        return array_key_exists((string) $value, self::OWNERS) ? $value : 'own_fleet';
    }

    public static function units(): Collection
    {
        return Machine::rentable()->orderBy('unit_id')->pluck('unit_id');
    }

    public static function models(): Collection
    {
        return Machine::rentable()->whereNotNull('model')->where('model', '!=', '')->distinct()->orderBy('model')->pluck('model');
    }

    /** Machine categories in use, by kind, then power, then height (ScissorElectric19 before ScissorElectric100). */
    public static function categories(): Collection
    {
        return Machine::rentable()->whereNotNull('category')->distinct()->pluck('category')->sort(SORT_NATURAL)->values();
    }

    /** @return Collection<int, object{machine: Machine, state: string, jobs: Collection, freeFrom: ?CarbonImmutable, note: ?string}> */
    public static function check(CarbonImmutable $start, CarbonImmutable $end, ?string $model, ?string $unit = null, ?string $owner = null, ?string $category = null): Collection
    {
        $machines = Machine::rentable()->with('serviceDue')
            ->when($model, fn ($q) => $q->where('model', $model))
            ->when($category, fn ($q) => $q->where('category', $category))
            ->when($owner, fn ($q) => $q->where('ownership', $owner))
            ->when($unit, fn ($q) => $q->where('unit_id', 'like', '%'.str_replace(['%', '_'], ['\\%', '\\_'], $unit).'%'))
            ->orderBy('unit_id')->get();
        $ids = $machines->pluck('id');

        $jobs = RentalJob::live()->with('client')->where('status', 'confirmed')->whereIn('machine_id', $ids)
            ->where('start_date', '<=', $end->toDateString())->where('end_date', '>=', $start->toDateString())
            ->orderBy('start_date')->get()->groupBy('machine_id');
        $openService = DB::table('service_tasks')->whereIn('machine_id', $ids)->whereNull('deleted_at')->where('done', false)
            ->pluck('machine_id')->flip();
        // DEMOB -> RI -> PDI -> ready (zul 20 Dec): machines between those steps are In service (still bookable).
        $stages = Readiness::stages($ids);
        // A machine on rent today but back before the new start date is still ready for the period; say so.
        $onRentNow = RentalJob::live()->where('status', 'confirmed')->whereIn('machine_id', $ids)
            ->where('start_date', '<=', today()->toDateString())->where('end_date', '>=', today()->toDateString())
            ->get()->keyBy('machine_id');

        // The next booking after the period: a machine is still ready for a gap before it.
        $next = RentalJob::live()->where('status', 'confirmed')->whereIn('machine_id', $ids)
            ->where('start_date', '>', $end->toDateString())->orderBy('start_date')->get()->unique('machine_id')->keyBy('machine_id');
        $order = array_flip(array_keys(self::STATES));

        return $machines->map(function (Machine $m) use ($jobs, $openService, $onRentNow, $next, $stages) {
            $booked = $jobs->get($m->id, collect());
            $due = $m->serviceDue;
            $note = null;
            if ($booked->isNotEmpty()) {
                $state = 'rented';
            } elseif ($openService->has($m->id)) {
                $state = 'service';
                $note = 'Open workshop task';
            } elseif (($stage = $stages[$m->id] ?? null) && $stage->stage !== 'pm') {
                $state = 'service';
                $note = $stage->note;
            } elseif ($stage) {
                // Inspections done, PM overdue: the PM note below says since when.
                $state = 'service';
            } else {
                $state = 'ready';
                $notes = [];
                if ($now = $onRentNow->get($m->id)) {
                    $notes[] = 'On rental now, back '.$now->end_date->format('j M Y');
                }
                if ($after = $next->get($m->id)) {
                    $notes[] = 'Next rental from '.$after->start_date->format('j M Y');
                }
                $note = $notes ? implode(' · ', $notes) : null;
            }
            if ($due?->next_pm_due && $state !== 'rented') {
                // PM due before or during the period: bookable, but flagged (PM can be done at site).
                $pmNote = $due->overdue ? 'PM overdue since '.$due->next_pm_due->format('j M Y') : null;
                if ($pmNote) {
                    $note = $note ? $pmNote.' · '.$note : $pmNote;
                }
            }
            $freeFrom = $booked->isNotEmpty() ? CarbonImmutable::parse($booked->max('end_date'))->addDay() : null;

            return (object) ['machine' => $m, 'state' => $state, 'jobs' => $booked, 'freeFrom' => $freeFrom, 'note' => $note];
        })->sortBy(fn ($r) => [$order[$r->state], $r->machine->unit_id])->values();
    }
}
