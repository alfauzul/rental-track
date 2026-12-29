<?php

namespace App\Support;

use App\Models\Machine;
use App\Models\Movement;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Our depots, and where each of our own machines is (zul 28 Dec, update-116). Cross rent machines have no depot. Marking a DEMOB done says which depot the machine
 * went to; Fleet > Set depots corrects it. While a machine is on rental its location is the rental site.
 * The list is kept in Settings > Depots. A DEMOB keeps the depot's name (movements.to_location), so history
 * stays readable after a depot is removed.
 */
class Depots
{
    /** @return Collection<int, string> depot id => name */
    public static function names(): Collection
    {
        return DB::table('depots')->orderBy('name')->pluck('name', 'id');
    }

    /** The site a machine is at now, or null when it is not on rental. $row is a row of Availability::check for today. */
    public static function site(?object $row): ?string
    {
        if (($row->state ?? null) !== 'rented') {
            return null;
        }
        // Not back yet from an ended rental: still at that site, whatever is booked next.
        $job = $row->late ?? $row->jobs->first();

        return $job?->site_name ?: 'Site not entered';
    }

    /**
     * Machines at each depot now, on rental ones left out.
     *
     * @param  Collection<int, int>  $rented  ids of the machines on rental
     * @return Collection<int, int> depot id => machines
     */
    public static function counts(Collection $rented): Collection
    {
        return Machine::where('ownership', 'own_fleet')->whereNotNull('depot_id')->whereNotIn('id', $rented)->groupBy('depot_id')->selectRaw('depot_id, COUNT(*) n')->pluck('n', 'depot_id');
    }

    /** Marking this move done asks for a depot: a DEMOB of one of our own machines. */
    public static function asked(Movement $move): bool
    {
        return $move->kind === 'demob' && $move->machine?->ownership === 'own_fleet';
    }

    /** Where a MOB starts and a DEMOB ends, next to the site at the other end (update-145). Null for a location transfer. */
    public static function column(Movement $move): ?string
    {
        return ['mob' => 'from_location', 'demob' => 'to_location'][$move->kind] ?? null;
    }

    /** The depot in our list a saved place stands for, or null. Glide wrote some as "Area > Depot". */
    public static function idOf(?string $place): ?int
    {
        $name = mb_strtolower(trim(Str::afterLast((string) $place, ' > ')));

        return self::names()->map(fn ($n) => mb_strtolower($n))->search($name) ?: null;
    }

    /**
     * What "Collected from" / "Deliver to" starts with: the saved place, else for a planned MOB of our own machine the
     * depot it stands in now. Nothing while it is still out on site, as it is not in its last depot then.
     */
    public static function place(Movement $move): ?string
    {
        $saved = $move->{self::column($move)};
        $machine = $move->machine;
        if ($saved || $move->kind !== 'mob' || $move->status !== 'planned' || $machine?->ownership !== 'own_fleet' || ! $machine->depot_id) {
            return $saved;
        }
        $last = Movement::live()->where('machine_id', $machine->id)->where('status', 'done')->whereIn('kind', ['mob', 'demob'])
            ->orderByRaw('COALESCE(done_at, planned_date) DESC, id DESC')->value('kind');

        return $last === 'mob' ? null : self::names()->get($machine->depot_id);
    }

    /** Puts the machine of a DEMOB just marked done in that depot, unless a later DEMOB already says where it is. */
    public static function arrived(Movement $demob, int $depotId): void
    {
        $later = Movement::live()->where('machine_id', $demob->machine_id)->where('id', '!=', $demob->id)
            ->where('kind', 'demob')->where('status', 'done')->where('done_at', '>', $demob->done_at)->exists();
        if (! $later) {
            $demob->machine?->update(['depot_id' => $depotId]);
        }
    }
}
