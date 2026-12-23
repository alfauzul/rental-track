<?php

namespace App\Hr;

use App\Models\InspectionReport;
use App\Models\Machine;
use App\Models\ServiceTask;
use App\Models\ServiceVisit;
use App\Models\Staff;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Service work on timesheets (update-77, zul 23 Dec): a completed PM / PDI / RI, a service call visit and a completed
 * workshop task each add one 1-hour activity for the person who did it and one for each helper. The activity counts at
 * once and keeps its "please review" label (needs_review) until the person opens and saves it.
 *
 * hr_auto_entries remembers what was added for whom, so completing something again never adds it twice and an activity
 * the person removed stays removed. When the day cannot take it (already sent or approved, month locked, on leave, or
 * more than 3 days ago with no timesheet) the entry is held, and the person adds it from the timesheet page.
 */
class AutoEntries
{
    public const HOURS = 1.0;

    /** Starting ids in hr_ts_options: HR may reword these items, the id stays. */
    private const OPTIONS = ['service' => ['activity', 1, 'Service / PDI'], 'repair' => ['activity', 2, 'Inspection / Repair / Troubleshoot'], 'own' => ['owner', 19, 'Own']];

    // ---- Called when service work is saved. Each returns a sentence for the page ("" when there is nothing to say).

    public static function report(InspectionReport $r): string
    {
        $people = in_array($r->kind, ['pm', 'pdi', 'receiving'], true) ? [$r->inspected_by_name, $r->helpers] : [null, []];

        return self::sync('report', $r->id, $r->report_date->toDateString(), ...$people);
    }

    public static function visit(ServiceVisit $v): string
    {
        if ($v->isImported()) {
            return '';
        }
        $people = $v->deleted_at ? [null, []] : [$v->attended_by, $v->helpers];

        return self::sync('visit', $v->id, $v->visited_at->toDateString(), ...$people);
    }

    /** Add only: a task that is reopened and done again keeps the activities from the first time. */
    public static function task(ServiceTask $t): string
    {
        return self::sync('task', $t->id, ($t->done_at ?? now())->toDateString(), $t->done_by, $t->helpers, true);
    }

    public static function known(string $source, int $id): bool
    {
        return DB::table('hr_auto_entries')->where('source', $source)->where('source_id', $id)->exists();
    }

    // ---- Held entries, on the person's own timesheet page --------------------------------------------------------

    /** @return array<string, list<string>> day => descriptions of what is waiting */
    public static function held(int $uid, string $from, string $to): array
    {
        $out = [];
        foreach (self::heldRows($uid)->whereBetween('work_date', [$from, $to])->orderBy('id')->get() as $e) {
            if ($row = self::activity($e->source, (int) $e->source_id)) {
                $out[$e->work_date][] = $row['description'];
            }
        }

        return $out;
    }

    /** Puts the day's held entries on its timesheet; returns how many went in. */
    public static function release(int $uid, string $d, int $sheet): int
    {
        $n = 0;
        foreach (self::heldRows($uid)->where('work_date', $d)->orderBy('id')->get() as $e) {
            $row = self::activity($e->source, (int) $e->source_id);
            if ($row && ($item = self::insert($uid, $d, $sheet, $row))) {
                DB::table('hr_auto_entries')->where('id', $e->id)->update(['held' => false, 'item_id' => $item]);
                $n++;
            }
        }

        return $n;
    }

    /** "Not needed": the day's held entries are not offered again. */
    public static function dismiss(int $uid, string $d): void
    {
        self::heldRows($uid)->where('work_date', $d)->update(['held' => false]);
    }

    public static function heldRows(int $uid): Builder
    {
        return DB::table('hr_auto_entries')->where('user_id', $uid)->where('held', true);
    }

    // ---- The work ------------------------------------------------------------------------------------------------

    /** Brings the activities of one piece of service work in line with who did it and when. */
    private static function sync(string $source, int $id, string $date, ?string $main, ?array $helpers, bool $addOnly = false): string
    {
        try {
            return DB::transaction(function () use ($source, $id, $date, $main, $helpers, $addOnly) {
                [$people, $unknown] = self::people($main, $helpers ?? []);
                $row = $people->isEmpty() ? null : self::activity($source, $id);
                $entries = fn () => DB::table('hr_auto_entries')->where('source', $source)->where('source_id', $id)->get()->keyBy('user_id');
                // One save at a time per person, always locked in the same order, so two taps cannot add an activity twice.
                DB::table('hr_profiles')->whereIn('staff_id', $people->pluck('id')->merge($entries()->keys()))->orderBy('staff_id')->lockForUpdate()->get();
                $have = $entries();

                if (! $addOnly) {
                    foreach ($have->except($people->pluck('id')->all()) as $e) {
                        self::withdraw($e);
                    }
                }
                $added = $held = [];
                foreach ($people as $p) {
                    $e = $have->get($p->id);
                    if ($e && ! $e->held && ($addOnly || self::refresh($e, $date, $row))) {
                        continue;
                    }
                    $sheet = self::sheetFor($p->id, $date);
                    $item = $sheet ? self::insert($p->id, $date, $sheet, $row) : null;
                    DB::table('hr_auto_entries')->updateOrInsert(['source' => $source, 'source_id' => $id, 'user_id' => $p->id],
                        ['work_date' => $date, 'item_id' => $item, 'held' => ! $item]);
                    $item ? $added[] = $p->name : $held[] = $p->name;
                }

                return self::note($added, $held, $unknown);
            }, 3);
        } catch (\Throwable $e) {
            // The report, visit or task is already saved: a timesheet problem must not lose it.
            Log::error('Timesheet entry for '.$source.' '.$id.': '.$e->getMessage());

            return 'It could not be added to the timesheets, so please add the activity there yourself.';
        }
    }

    private static function note(array $added, array $held, array $unknown): string
    {
        $s = [];
        if ($added) {
            $s[] = 'Added to the timesheet of '.self::names($added).', to review.';
        }
        if ($held) {
            $s[] = 'Waiting on the timesheet page of '.self::names($held).', because that day cannot be changed right now.';
        }
        if ($unknown) {
            $s[] = 'Not added to a timesheet for '.self::names($unknown).' (not in the HR list).';
        }

        return implode(' ', $s);
    }

    private static function names(array $n): string
    {
        return collect($n)->unique()->join(', ', ' and ');
    }

    /**
     * The HR people behind the typed name and the ticked helpers, and the names that are not in HR.
     * People who do not submit timesheets are in neither: nothing is added for them.
     *
     * @return array{Collection, list<string>}
     */
    private static function people(?string $main, array $helpers): array
    {
        $staff = Staff::whereIn('id', $helpers)->get();
        $unknown = [];
        $main = trim((string) $main);
        if ($main !== '') {
            $same = Staff::where('active', true)->where('name', $main)->get();
            // Two people with one name: the signed-in person, else the only one in the service team.
            $service = $same->where('role', 'service');
            $who = $same->count() < 2 ? $same->first() : ($same->firstWhere('id', auth()->id()) ?? ($service->count() === 1 ? $service->first() : null));
            $who ? $staff->prepend($who) : $unknown[] = $main;
        }
        [$in, $out] = $staff->unique('id')->partition(fn ($s) => Hr::isMember($s));

        return [$in->filter(fn ($s) => Hr::submitsTimesheets($s))->values(), array_merge($unknown, $out->pluck('name')->all())];
    }

    /** The day's open timesheet (a new draft when there is none), or null when the day cannot take an activity now. */
    private static function sheetFor(int $uid, string $d): ?int
    {
        if ($d > date('Y-m-d') || Hr::locked($d) || Hr::hasLeave($uid, $d)) {
            return null;
        }
        if ($h = Hr::row('SELECT id,status FROM hr_timesheets WHERE user_id=? AND work_date=?', [$uid, $d])) {
            return in_array($h['status'], ['draft', 'rejected'], true) ? (int) $h['id'] : null;
        }

        // A late timesheet is counted against the person, so only they may start one.
        return Hr::isLate($d) ? null : DB::table('hr_timesheets')->insertGetId(['user_id' => $uid, 'work_date' => $d, 'status' => 'draft']);
    }

    /** Adds the activity, or returns null when the day would go over 24 hours. */
    private static function insert(int $uid, string $d, int $sheet, array $row): ?int
    {
        $hours = (float) DB::table('hr_timesheet_items')->where('ts_id', $sheet)->sum('hours') + Hr::offHours($uid, $d);
        if ($hours + self::HOURS > 24) {
            return null;
        }
        $item = DB::table('hr_timesheet_items')->insertGetId($row + ['ts_id' => $sheet, 'site' => '', 'hours' => self::HOURS, 'needs_review' => true]);
        Hr::recalc($sheet);

        return $item;
    }

    /** The activity of an entry while it may still be changed for the person: not reviewed yet, on a day that is still open. */
    private static function untouched(object $e): ?object
    {
        $i = $e->item_id ? DB::table('hr_timesheet_items as i')->join('hr_timesheets as t', 't.id', '=', 'i.ts_id')->where('i.id', $e->item_id)
            ->where('i.needs_review', true)->whereIn('t.status', ['draft', 'rejected'])->first(['i.id', 'i.ts_id', 't.work_date']) : null;

        return $i && ! Hr::locked($i->work_date) ? $i : null;
    }

    /** Updates an activity nobody has reviewed. False: the day changed, so it has to go on another timesheet. */
    private static function refresh(object $e, string $date, array $row): bool
    {
        if (! ($i = self::untouched($e))) {
            return true; // reviewed, sent or removed by the person: theirs now
        }
        if ($i->work_date === $date) {
            DB::table('hr_timesheet_items')->where('id', $i->id)->update($row);

            return true;
        }
        self::take($i);

        return false;
    }

    /** The person is no longer on this work: takes back what they have not reviewed. */
    private static function withdraw(object $e): void
    {
        if (! $e->held) {
            if (! ($i = self::untouched($e))) {
                return;
            }
            self::take($i);
        }
        DB::table('hr_auto_entries')->where('id', $e->id)->delete();
    }

    private static function take(object $i): void
    {
        DB::table('hr_timesheet_items')->where('id', $i->id)->delete();
        Hr::tidySheet((int) $i->ts_id);
    }

    /** What goes in the activity (site is left for the person), or null when the work no longer exists. */
    private static function activity(string $source, int $id): ?array
    {
        $loc = null;
        $issue = $client = '';
        if ($source === 'report') {
            if (! ($r = InspectionReport::live()->with('machine')->find($id))) {
                return null;
            }
            [$kind, $machine, $text] = ['service', $r->machine, $r->workName().', '.$r->report_no];
            $client = $r->client_machine ? trim($r->client_model.' '.$r->client_serial_no) : '';
        } elseif ($source === 'visit') {
            if (! ($v = ServiceVisit::live()->with('call.machine')->find($id))) {
                return null;
            }
            [$kind, $machine, $issue] = ['repair', $v->call->machine, $v->call->number()];
            $text = $issue.': '.($v->work_done ?: $v->call->issue);
            $loc = $v->call->in_house ? 'in_house' : null;
        } else {
            if (! ($t = ServiceTask::live()->with('machine')->find($id))) {
                return null;
            }
            [$kind, $machine, $text] = ['repair', $t->machine, 'Workshop task: '.$t->item];
        }

        return ['activity' => self::option($kind), 'loc' => $loc, 'issue_no' => $issue, 'owner_name' => self::owner($machine),
            'machine_id' => mb_substr($machine->unit_id ?? $client, 0, 80), 'description' => mb_strimwidth(trim($text, ' :'), 0, 400, '…')];
    }

    /** Own for our own fleet; anything else is left for the person to pick (zul 23 Dec). */
    private static function owner(?Machine $m): string
    {
        return $m?->ownership === 'own_fleet' ? self::option('own') : '';
    }

    private static function option(string $k): string
    {
        [$kind, $id, $label] = self::OPTIONS[$k];

        return DB::table('hr_ts_options')->where('id', $id)->where('kind', $kind)->value('label') ?? $label;
    }
}
