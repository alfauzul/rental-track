<?php

namespace App\Support;

use App\Hr\Hr;
use App\Models\Staff;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who is using the app now, and when each person last did (update-102).
 * Opening a page counts, and so does using a page that stays open (js/online.js reports that once a minute).
 * A person is online for MINUTES after that, or until they sign out. staff.last_active_at stays, for admins on the Staff page.
 */
class Online
{
    public const MINUTES = 5;

    /** Written at most once a minute per person. */
    public static function touch(Staff $staff): void
    {
        if ($staff->online_until && $staff->last_active_at?->gt(now()->subMinute())) {
            return;
        }
        self::write($staff, ['last_active_at' => now(), 'online_until' => now()->addMinutes(self::MINUTES)]);
    }

    /** Signed out: offline straight away. Another device still in use puts them back within a minute. */
    public static function leave(Staff $staff): void
    {
        self::write($staff, ['online_until' => null]);
    }

    /** The people online, the viewer first. Photos only for HR members, as everywhere else (HrController::photo). */
    public static function people(Staff $viewer): Collection
    {
        try {
            $rows = DB::table('staff AS s')->leftJoin('hr_profiles AS p', 'p.staff_id', '=', 's.id')
                ->where('s.active', true)->where('s.online_until', '>', now())
                ->orderByRaw('s.id = ? DESC, COALESCE(p.short_name, s.name)', [$viewer->id])
                ->get(['s.id', 's.name AS full_name', 'p.photo', DB::raw('COALESCE(p.short_name, s.name) AS name')]);
        } catch (QueryException) {
            return collect(); // the update's SQL has not been run yet
        }
        $photos = Hr::isMember($viewer);

        return $rows->map(fn ($r) => (object) [
            'name' => $r->name,
            'full_name' => $r->full_name,
            'me' => (int) $r->id === $viewer->id,
            'initials' => (new Staff(['name' => $r->name]))->initials(),
            'photo' => $photos && $r->photo ? route('hr.photo', ['staff' => $r->id, 'v' => substr(md5($r->photo), 0, 8)]) : null,
        ]);
    }

    /** Never stops a page from opening: without the update's SQL the columns are missing. */
    private static function write(Staff $staff, array $values): void
    {
        try {
            DB::table('staff')->where('id', $staff->id)->update($values);
            $staff->forceFill($values)->syncOriginalAttributes(array_keys($values));
        } catch (QueryException $e) {
            if ($e->getCode() !== '42S22') { // unknown column
                report($e);
            }
        }
    }
}
