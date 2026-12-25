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

    /** Ids of the active people online now. */
    public static function ids(): Collection
    {
        try {
            return DB::table('staff')->where('active', true)->where('online_until', '>', now())->pluck('id');
        } catch (QueryException) {
            return collect(); // the update's SQL has not been run yet
        }
    }

    public static function count(): int
    {
        return self::ids()->count();
    }

    /**
     * My Team: everyone active in the app, those online first. Only what is needed to call a colleague: no email, role or
     * access. Photos only for HR members, as everywhere else (HrController::photo).
     */
    public static function team(Staff $viewer): Collection
    {
        $online = self::ids()->flip();
        $photos = Hr::isMember($viewer);

        return Staff::query()->leftJoin('hr_profiles AS p', 'p.staff_id', '=', 'staff.id')->where('staff.active', true)
            ->orderBy('staff.name')->get(['staff.id', 'staff.name', 'staff.phone', 'p.photo'])
            ->map(fn (Staff $s) => (object) [
                'id' => $s->id,
                'name' => $s->name,
                'phone' => $s->phone,
                'tel' => preg_replace('/[^0-9+]/', '', (string) $s->phone),
                'me' => $s->id === $viewer->id,
                'online' => $online->has($s->id),
                'initials' => $s->initials(),
                'photo' => $photos && $s->photo ? route('hr.photo', ['staff' => $s->id, 'v' => substr(md5($s->photo), 0, 8)]) : null,
            ])->sortByDesc('online')->values();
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
