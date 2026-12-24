<?php

namespace App\Support;

use App\Hr\Hr;
use App\Models\Staff;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Accounts and access levels of the staff. Shared by HR Admin > Staff (update-82) and Team access; admins only. */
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
}
