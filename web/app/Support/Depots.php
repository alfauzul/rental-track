<?php

namespace App\Support;

use App\Models\Machine;
use App\Models\Movement;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Our depots, and where each machine is (zul 28 Dec, update-115). Marking a DEMOB done says which depot the machine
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
        return Machine::whereNotNull('depot_id')->whereNotIn('id', $rented)->groupBy('depot_id')->selectRaw('depot_id, COUNT(*) n')->pluck('n', 'depot_id');
    }

    /** Puts the machine of a DEMOB just marked done in that depot, unless a later DEMOB already says where it is. */
    public static function arrived(Movement $demob, ?int $depotId): void
    {
        $later = Movement::live()->where('machine_id', $demob->machine_id)->where('id', '!=', $demob->id)
            ->where('kind', 'demob')->where('status', 'done')->where('done_at', '>', $demob->done_at)->exists();
        if (! $later) {
            $demob->machine?->update(['depot_id' => $depotId]);
        }
    }
}
