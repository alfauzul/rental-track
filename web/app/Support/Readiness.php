<?php

namespace App\Support;

use App\Models\ServiceCall;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * From DEMOB to Rental ready (zul 20 Dec). Own fleet only (cross rent machines are not inspected by us).
 *
 *   DEMOB done            -> In service, waiting for the receiving inspection (RI)
 *   RI completed          -> In service, waiting for the pre-delivery inspection (PDI)
 *   PDI completed         -> Rental ready, unless a PM is overdue (then In service until the PM is done)
 *   PDI older than 7 days -> In service again, waiting for a new PDI
 *
 * Each step can be switched off, and the 7 days changed, in Settings > Service (ReadyRules).
 * A machine whose last done movement is a MOB is out on site, so none of this applies until it comes back.
 * A DEMOB whose RI was cleared (movements.ri_cleared_for, update-151) goes straight to the PDI step.
 * A machine never demobbed in the app (e.g. new to the fleet) only needs a PDI that is still valid.
 */
class Readiness
{
    public const STAGES = [
        'ri' => 'Waiting for receiving inspection',
        'pdi' => 'Waiting for pre-delivery inspection',
        'pdi_old' => 'PDI older than %s, waiting for a new PDI',
        'pm' => 'Waiting for scheduled maintenance (PM overdue)',
    ];

    /**
     * Machines that are not rental ready yet, for the given machine ids.
     *
     * @return array<int, object{stage: string, note: string, since: ?CarbonImmutable}>
     */
    public static function stages(iterable $ids): array
    {
        $ids = collect($ids)->values();
        if ($ids->isEmpty()) {
            return [];
        }
        $own = DB::table('machines')->whereIn('id', $ids)->where('ownership', 'own_fleet')->pluck('id');
        if ($own->isEmpty()) {
            return [];
        }
        $lastMove = fn (string $kind) => DB::table('movements')->whereIn('machine_id', $own)->whereNull('deleted_at')
            ->where('kind', $kind)->where('status', 'done')->whereNotNull('done_at')
            ->groupBy('machine_id')->selectRaw('machine_id, max(done_at) at')->pluck('at', 'machine_id');
        $lastReport = fn (string $kind) => DB::table('inspection_reports')->whereIn('machine_id', $own)->whereNull('deleted_at')
            ->where('kind', $kind)->where('status', 'completed')
            ->groupBy('machine_id')->selectRaw('machine_id, max(report_date) at')->pluck('at', 'machine_id');
        $demob = $lastMove('demob');
        $mob = $lastMove('mob');
        $ri = $lastReport('receiving');
        $pdi = $lastReport('pdi');
        // DEMOBs from the move out of Glide that need no RI any more (zul 29 Dec). Holds only while done_at is the same:
        // a DEMOB undone and marked done again, or any later one, needs its RI as usual.
        $cleared = DB::table('movements')->whereIn('machine_id', $own)->whereNull('deleted_at')
            ->where('kind', 'demob')->where('status', 'done')->whereColumn('ri_cleared_for', 'done_at')
            ->groupBy('machine_id')->selectRaw('machine_id, max(done_at) at')->pluck('at', 'machine_id');
        $overdue = DB::table('machine_service_due')->whereIn('machine_id', $own)->where('overdue', 1)->pluck('machine_id')->flip();

        [$needRi, $needPdi, $needPm] = [ReadyRules::on('ri'), ReadyRules::on('pdi'), ReadyRules::on('pm')];
        $validDays = ReadyRules::pdiDays();
        $day = fn ($v) => $v ? CarbonImmutable::parse($v)->startOfDay() : null;
        $today = CarbonImmutable::today();
        $out = [];
        foreach ($own as $id) {
            $d = $day($demob[$id] ?? null);
            $m = $day($mob[$id] ?? null);
            // Out on site: mobbed after its last demob (or mobbed and never demobbed).
            if ($m && (! $d || ($mob[$id] > $demob[$id]))) {
                continue;
            }
            $r = $day($ri[$id] ?? null);
            $p = $day($pdi[$id] ?? null);
            if ($d && (! $r || $r->lt($d)) && ($cleared[$id] ?? null) === $demob[$id]) {
                $r = $d;
            }
            if ($needRi && $d && (! $r || $r->lt($d))) {
                $out[$id] = self::stage('ri', $d);

                continue;
            }
            $from = $d && $needRi ? $d->max($r) : $d;
            if ($needPdi && (! $p || ($from && $p->lt($from)))) {
                $out[$id] = self::stage('pdi', $from);

                continue;
            }
            if ($needPdi && $validDays && $p->diffInDays($today) > $validDays) {
                $out[$id] = self::stage('pdi_old', $p->addDays($validDays + 1));

                continue;
            }
            if ($needPm && $overdue->has($id)) {
                $out[$id] = self::stage('pm', null);
            }
        }

        return $out;
    }

    /** Was the machine out on site at that time: its last done movement by then is a MOB. */
    public static function onSite(int $machineId, \DateTimeInterface $at): bool
    {
        $last = fn (string $kind) => DB::table('movements')->where('machine_id', $machineId)->whereNull('deleted_at')
            ->where('kind', $kind)->where('status', 'done')->where('done_at', '<=', $at)->max('done_at');
        $mob = $last('mob');

        return $mob !== null && $mob > (string) $last('demob');
    }

    /** One machine: its stage, or null when it is rental ready (or out on site, or not ours). */
    public static function of(int $machineId): ?object
    {
        return self::stages([$machineId])[$machineId] ?? null;
    }

    /**
     * Open work that keeps a machine In service, own fleet or cross rent.
     *
     * @return array<int, array{0: string, 1: string}> machine id => [rule, note]
     */
    public static function openWork(): array
    {
        $calls = ReadyRules::on('call')
            ? ServiceCall::live()->open()->whereNotNull('machine_id')->pluck('machine_id')->mapWithKeys(fn ($id) => [$id => ['call', 'Open service call']])->all() : [];
        $tasks = ReadyRules::on('task')
            ? DB::table('service_tasks')->whereNull('deleted_at')->where('done', false)->whereNotNull('machine_id')->pluck('machine_id')
                ->mapWithKeys(fn ($id) => [$id => ['task', 'Open workshop task']])->all() : [];

        return $tasks + $calls;
    }

    private static function stage(string $stage, ?CarbonImmutable $since): object
    {
        return (object) ['stage' => $stage, 'note' => sprintf(self::STAGES[$stage], ReadyRules::count(ReadyRules::pdiDays() ?? 0, 'day')), 'since' => $since];
    }
}
