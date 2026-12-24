<?php

namespace App\Http\Controllers;

use App\Billing\DailySummary;
use App\Billing\MonthlySummary;
use App\Hr\Hr;
use App\Models\Staff;
use App\Support\Access;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** The Settings page and its sections (update-82). Google Drive's own actions are in DriveController. */
class SettingsController extends Controller
{
    /** Opens the first section this person may see. */
    public function index(Request $request)
    {
        $first = array_key_first(Settings::pages($request->user()));
        abort_unless($first, 403);

        return redirect()->route($first);
    }

    /** What each role may see and change by default. */
    public function access(Request $request)
    {
        $role = $request->query('role');
        $role = is_string($role) && isset(Access::ROLES[$role]) ? $role : 'admin';
        $people = Staff::where('active', true)->where('role', $role)->pluck('id');

        return view('settings.access', [
            'role' => $role, 'levels' => Access::roleDefaults()[$role], 'people' => $people->count(),
            'custom' => DB::table('staff_access')->whereIn('staff_id', $people)->whereIn('module', array_keys(Access::roleModules()))->distinct()->count('staff_id'),
            'active' => Staff::where('active', true)->count(), 'hrAdmin' => Hr::isAdmin($request->user()),
        ]);
    }

    public function saveAccess(Request $request)
    {
        $rules = ['role' => ['required', Rule::in(array_keys(Access::ROLES))]];
        foreach (Access::roleModules() as $key => $_) {
            $rules["m.$key"] = ['required', Rule::in(array_keys(Access::LEVELS))];
        }
        $data = $request->validate($rules);
        $before = Access::roleDefaults()[$data['role']];
        Access::saveDefaults($data['role'], $data['m']);
        $changes = [];
        foreach ($data['m'] as $m => $level) {
            if ($level !== $before[$m]) {
                $changes[] = Access::MODULES[$m]['name'].": {$before[$m]} to $level";
            }
        }
        if ($changes) {
            Hr::audit((int) $request->user()->id, 'default_access', 'settings', null, Access::ROLES[$data['role']].'. '.implode(', ', $changes));
        }

        return redirect()->route('settings.access', ['role' => $data['role']])->with('status', 'Default access for '.Access::ROLES[$data['role']].' saved.');
    }

    /** Work time and Activity types: drawn by public/js/hr.js, like the HR pages. */
    public function hr(Request $request, string $page)
    {
        abort_unless(Hr::isAdmin($request->user()), 403);

        return view('settings.hr', ['page' => $page]);
    }

    /** Account settings: the invoice emails, on/off and who gets them. */
    public function edit()
    {
        return view('settings.accounts', [
            'dailyOn' => DailySummary::enabled(),
            'dailyTo' => implode('; ', DailySummary::recipients()),
            'monthlyOn' => MonthlySummary::enabled(),
            'monthlyTo' => implode('; ', MonthlySummary::recipients()),
        ]);
    }

    public function update(Request $request)
    {
        $request->validate(['daily_to' => ['nullable', 'string', 'max:2000'], 'monthly_to' => ['nullable', 'string', 'max:2000']]);
        $daily = Settings::emails($request->input('daily_to'));
        $monthly = Settings::emails($request->input('monthly_to'));

        validator($request->all())->after(function (Validator $v) use ($request, $daily, $monthly) {
            foreach (['daily' => $daily, 'monthly' => $monthly] as $key => $list) {
                foreach ($list as $email) {
                    if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                        $v->errors()->add($key.'_to', '"'.$email.'" is not a valid email address.');
                    }
                }
                if ($request->boolean($key.'_on') && ! $list) {
                    $v->errors()->add($key.'_to', 'Enter at least one email address, or untick the box.');
                }
                if (count($list) > 30) {
                    $v->errors()->add($key.'_to', 'At most 30 addresses.');
                }
            }
        })->validate();

        $by = $request->user()->name;
        Settings::set('invoice_daily_enabled', $request->boolean('daily_on') ? '1' : '0', $by);
        Settings::set('invoice_daily_to', implode('; ', $daily), $by);
        Settings::set('invoice_monthly_enabled', $request->boolean('monthly_on') ? '1' : '0', $by);
        Settings::set('invoice_monthly_to', implode('; ', $monthly), $by);

        return redirect()->route('settings.accounts')->with('status', 'Settings saved.');
    }

    /** Sends one now to the saved list, so the admin can check it arrives (even if switched off). */
    public function test(string $which)
    {
        try {
            $n = $which === 'daily' ? DailySummary::send(true, true) : MonthlySummary::send(null, true);
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', 'The email could not be sent right now. Please try again later.');
        }

        return back()->with($n ? 'status' : 'error', $n
            ? 'Test email sent to '.$n.' '.str('address')->plural($n).'.'
            : 'Nothing sent. Save at least one email address first.');
    }
}
