<?php

namespace App\Support;

use App\Models\Machine;
use App\Models\RentalJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Which machines can take a new rental for a period: rental ready first, then in service
 * (open workshop task, or between DEMOB and a fresh PDI: see Readiness), then on rental (booked on a confirmed job in the period),
 * each with the bookings that block it and the day it is free again.
 * Which of these hold a machine back is set in Settings > Service (ReadyRules).
 * A machine whose rental ended without a DEMOB done is still On rental today (RentalJob::awaitingDemob).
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

    /** Machine categories in use, in the order of Machine::categoryOrder(). */
    public static function categories(): Collection
    {
        return Machine::rentable()->whereNotNull('category')->distinct()->pluck('category')->sortBy(fn ($c) => Machine::categoryOrder($c))->values();
    }

    /** @return Collection<int, object{machine: Machine, state: string, jobs: Collection, freeFrom: ?CarbonImmutable, note: ?string, late: ?RentalJob, block: ?string}> */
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
        $openWork = Readiness::openWork();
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
        $late = RentalJob::awaitingDemob()->with('client')->whereIn('machine_id', $ids)->orderBy('end_date')->get()->keyBy('machine_id');
        $lateHolds = ReadyRules::on('demob');
        $fromToday = $start->lte(CarbonImmutable::today());

        return $machines->map(function (Machine $m) use ($jobs, $openWork, $onRentNow, $next, $stages, $late, $lateHolds, $fromToday) {
            $booked = $jobs->get($m->id, collect());
            $out = $late->get($m->id);
            $due = $m->serviceDue;
            $note = null;
            $block = null; // the ReadyRules rule that holds it back
            $lateNote = $out ? 'Rental ended '.$out->end_date->format('j M Y').', DEMOB not done' : null;
            if ($booked->isNotEmpty()) {
                $state = 'rented';
                $note = $lateNote;
            } elseif ($out && $fromToday && $lateHolds) {
                // Still out: On rental until the DEMOB is marked done.
                $state = 'rented';
                $block = 'demob';
                $note = $lateNote;
            } elseif ($work = $openWork[$m->id] ?? null) {
                $state = 'service';
                [$block, $note] = $work;
            } elseif (($stage = $stages[$m->id] ?? null) && $stage->stage !== 'pm') {
                $state = 'service';
                $block = $stage->stage === 'pdi_old' ? 'pdi' : $stage->stage;
                $note = $stage->note;
            } elseif ($stage) {
                // Inspections done, PM overdue: the PM note below says since when.
                $state = 'service';
                $block = 'pm';
            } else {
                $state = 'ready';
                $notes = array_filter([$lateNote]);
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

            return (object) ['machine' => $m, 'state' => $state, 'jobs' => $out && $fromToday && $lateHolds ? $booked->concat([$out])->unique('id')->values() : $booked,
                'freeFrom' => $freeFrom, 'note' => $note, 'late' => $out, 'block' => $block];
        })->sortBy(fn ($r) => [$order[$r->state], $r->machine->unit_id])->values();
    }
}
