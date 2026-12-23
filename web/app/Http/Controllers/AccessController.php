<?php

namespace App\Http\Controllers;

use App\Hr\Hr;
use App\Models\Staff;
use App\Support\Access;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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

    public function team(Request $request)
    {
        $show = $request->query('show') === 'inactive' ? 'inactive' : 'active';

        return view('team.index', [
            'show' => $show,
            'people' => Staff::where('active', $show === 'active')->orderBy('name')->get(),
            'counts' => ['active' => Staff::where('active', true)->count(), 'inactive' => Staff::where('active', false)->count()],
        ]);
    }

    public function create()
    {
        return view('team.form', ['person' => new Staff(['role' => 'view_only', 'active' => true]), 'supervisors' => $this->supervisors(null)]);
    }

    public function store(Request $request)
    {
        $data = $this->details($request, null);
        $staff = Staff::forceCreate($data + ['role' => $request->validate(['role' => ['required', Rule::in(array_keys(Access::ROLES))]])['role']]);

        return redirect()->route('team.show', $staff)->with('status', $staff->name.' added. They set their password with "Forgot your password?" on the sign-in page.');
    }

    public function edit(Staff $staff)
    {
        return view('team.form', ['person' => $staff, 'supervisors' => $this->supervisors($staff)]);
    }

    public function update(Request $request, Staff $staff)
    {
        $data = $this->details($request, $staff);
        if ($staff->is($request->user()) && ! $data['active']) {
            return back()->withInput()->with('error', 'You cannot set yourself to inactive. Ask another admin.');
        }
        $emailChanged = $staff->email !== $data['email'];
        $staff->forceFill($data)->save();
        if ($emailChanged || ! $data['active']) {
            DB::table('password_reset_tokens')->where('email', $staff->getOriginal('email'))->delete();
        }

        return redirect()->route('team.show', $staff)->with('status', $data['active'] ? 'Details saved.' : $staff->name.' is now inactive and cannot sign in.');
    }

    /** Removes the person from the team list. History keeps their name (it is stored as text on each record). */
    public function destroy(Request $request, Staff $staff)
    {
        if ($staff->is($request->user())) {
            return back()->with('error', 'You cannot remove yourself.');
        }
        foreach (['hr_attendance', 'hr_leaves', 'hr_timeoffs', 'hr_timesheets', 'hr_leave_years'] as $t) {
            if (DB::table($t)->where('user_id', $staff->id)->exists()) {
                return back()->with('error', $staff->name.' has HR records (leave, timesheet or attendance), so the account is kept. Set it to inactive instead.');
            }
        }
        DB::table('password_reset_tokens')->where('email', $staff->email)->delete();
        $name = $staff->name;
        $staff->delete();

        return redirect()->route('team')->with('status', $name.' removed.');
    }

    /** Active people to pick as supervisor, plus the person's current supervisor if no longer active. */
    private function supervisors(?Staff $staff): array
    {
        $names = Staff::where('active', true)->when($staff, fn ($q) => $q->where('id', '!=', $staff->id))
            ->orderBy('name')->pluck('name')->unique()->values()->all();
        if ($staff?->supervisor && ! in_array($staff->supervisor, $names, true)) {
            $names[] = $staff->supervisor;
        }

        return $names;
    }

    /** @return array{name: string, email: string, phone: ?string, supervisor: ?string, active: bool} */
    private function details(Request $request, ?Staff $staff): array
    {
        $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:190', Rule::unique('staff', 'email')->ignore($staff?->id)],
            'phone' => ['nullable', 'string', 'max:50'],
            'supervisor' => ['nullable', 'string', 'max:255', Rule::in($this->supervisors($staff))],
        ], ['email.unique' => 'Someone on the team already uses this email.', 'supervisor.in' => 'Pick the supervisor from the list of active staff.']);

        return $data + ['active' => $request->boolean('active')];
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
        $before = Access::levelsFor($staff)['hr_admin'];
        $after = $data['m']['hr_admin'] ?? $before;
        if ($before === 'edit' && $after !== 'edit' && ! DB::table('hr_people')->where('active', 1)->where('hr_admin', 'edit')->where('id', '<>', $staff->id)->exists()) {
            return back()->with('error', 'Nobody else can edit HR Admin. Give another person in HR Edit first.');
        }
        Access::save($staff, $data['role'], $data['m'] ?? []);
        if ($after !== $before) {
            Hr::audit((int) $request->user()->id, 'hr_admin_access', 'staff', $staff->id, "{$staff->name}: $before to $after");
        }

        return back()->with('saved', true)->with('notInHr', $after !== 'none' && ! Hr::isMember($staff));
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
