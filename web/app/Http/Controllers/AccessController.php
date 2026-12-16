<?php

namespace App\Http\Controllers;

use App\Models\Staff;
use App\Support\Access;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AccessController extends Controller
{
    public function profile(Request $request)
    {
        $me = $request->user();

        return view('pages.profile', [
            'person' => $me,
            'levels' => Access::levelsFor($me),
            'defaults' => Access::roleDefaults(),
            'canEdit' => $me->isAdmin(),
            'activeCount' => Staff::where('active', true)->count(),
        ]);
    }

    public function team()
    {
        return view('team.index', ['people' => Staff::orderByDesc('active')->orderBy('name')->get()]);
    }

    public function member(Staff $staff)
    {
        return view('team.show', [
            'person' => $staff,
            'levels' => Access::levelsFor($staff),
            'defaults' => Access::roleDefaults(),
        ]);
    }

    public function save(Request $request, Staff $staff)
    {
        $rules = ['role' => ['required', Rule::in(array_keys(Access::ROLES))]];
        foreach (Access::MODULES as $key => $_) {
            $rules["m.$key"] = ['nullable', Rule::in(array_keys(Access::LEVELS))];
        }
        $data = $request->validate($rules);
        if ($staff->is($request->user()) && $data['role'] !== 'admin') {
            return back()->with('error', 'You cannot remove your own admin role. Ask another admin.');
        }
        Access::save($staff, $data['role'], $data['m'] ?? []);

        return back()->with('saved', true);
    }

    /**
     * Admin sets a new temporary password. It is shown to the admin once, to pass on in person;
     * the person must choose their own at next sign-in, and any open sessions of theirs end.
     */
    public function resetPassword(Request $request, Staff $staff)
    {
        if ($staff->is($request->user())) {
            return back()->with('error', 'Change your own password from Profile > Change password.');
        }
        $temporary = self::temporaryPassword();
        $staff->forceFill(['password' => $temporary, 'must_change_password' => true])->save();

        return back()->with('temporary_password', $temporary);
    }

    /** 10 characters, letters and numbers, leaving out look-alikes (0/O, 1/l/I) so it is easy to read out. */
    private static function temporaryPassword(): string
    {
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
        do {
            $p = '';
            for ($i = 0; $i < 10; $i++) {
                $p .= $chars[random_int(0, strlen($chars) - 1)];
            }
        } while (! preg_match('/[A-Za-z]/', $p) || ! preg_match('/\d/', $p));

        return $p;
    }
}
