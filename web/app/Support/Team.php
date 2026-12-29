<?php

namespace App\Support;

use App\Hr\Hr;
use App\Models\Staff;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Accounts and access levels of the staff. Used by the staff form (HR Admin > Staff, or Settings > Staff); admins only. */
class Team
{
    /** Checks name, email and phone. @return array{name: string, email: string, phone: ?string} */
    public static function account(array $input, ?Staff $staff): array
    {
        return validator(['email' => Str::lower(trim((string) ($input['email'] ?? '')))] + $input, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:190', Rule::unique('staff', 'email')->ignore($staff?->id)],
            'phone' => ['nullable', 'string', 'max:50'],
        ], ['email.unique' => 'Someone on the team already uses this email.'])->validate();
    }

    /** Saves changed details. A password link sent to an old email, or to someone now inactive, stops working. */
    public static function update(Staff $staff, array $data): void
    {
        $old = $staff->email;
        $staff->forceFill($data)->save();
        if ($old !== $staff->email || ! $staff->active) {
            DB::table('password_reset_tokens')->where('email', $old)->delete();
        }
        if ($old && $old !== $staff->email) {
            EmailNotices::replaceAddress($old, $staff->email, $staff->name);
        }
    }

    /** Sets a person's role and levels. @return string|null why it was refused */
    public static function setAccess(Staff $by, Staff $staff, string $role, array $levels): ?string
    {
        if ($staff->is($by) && $role !== 'admin') {
            return 'You cannot remove your own admin role. Ask another admin.';
        }
        $before = Access::levelsFor($staff)['hr_admin'];
        $after = $levels['hr_admin'] ?? $before;
        if ($before === 'edit' && $after !== 'edit' && ! DB::table('hr_people')->where('active', 1)->where('hr_admin', 'edit')->where('id', '<>', $staff->id)->exists()) {
            return 'Nobody else can edit HR Admin. Give another person in HR Edit first.';
        }
        Access::save($staff, $role, $levels);
        if ($after !== $before) {
            Hr::audit((int) $by->id, 'hr_admin_access', 'staff', $staff->id, "{$staff->name}: $before to $after");
        }

        return null;
    }

    /**
     * Sets a new temporary password and returns it, to be shown once and passed on in person. The person must choose
     * their own at next sign-in, and any open sessions of theirs end.
     */
    public static function temporaryPassword(Staff $staff): string
    {
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789'; // no look-alikes (0/O, 1/l/I), easy to read out
        do {
            $p = '';
            for ($i = 0; $i < 10; $i++) {
                $p .= $chars[random_int(0, strlen($chars) - 1)];
            }
        } while (! preg_match('/[A-Za-z]/', $p) || ! preg_match('/\d/', $p));
        $staff->forceFill(['password' => $p, 'must_change_password' => true])->save();

        return $p;
    }

    /** Deletes the account. History keeps the name (it is stored as text on each record). @return string|null why it was refused */
    public static function remove(Staff $by, Staff $staff): ?string
    {
        if ($staff->is($by)) {
            return 'You cannot remove yourself.';
        }
        foreach (['hr_attendance', 'hr_clock_days', 'hr_leaves', 'hr_timeoffs', 'hr_timesheets', 'hr_timesheet_rejects', 'hr_leave_years'] as $t) {
            if (DB::table($t)->where('user_id', $staff->id)->exists()) {
                return $staff->name.' has HR records (leave, timesheet or attendance), so the account is kept. Untick Active instead.';
            }
        }
        DB::table('password_reset_tokens')->where('email', $staff->email)->delete();
        $staff->delete();

        return null;
    }
}
