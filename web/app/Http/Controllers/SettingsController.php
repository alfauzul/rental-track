<?php

namespace App\Http\Controllers;

use App\Billing\DailySummary;
use App\Billing\MonthlySummary;
use App\Hr\Hr;
use App\Models\Staff;
use App\Support\Access;
use App\Support\Availability;
use App\Support\EmailNotices;
use App\Support\ReadyRules;
use App\Support\Settings;
use App\Support\SideMenu;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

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
            'hrAdmin' => Hr::isAdmin($request->user()),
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

    /** The side menu everyone gets until they make their own (update-91). */
    public function menu()
    {
        return view('settings.menu', ['items' => SideMenu::editable(null), 'custom' => Staff::where('active', true)->whereNotNull('side_menu')->count()]);
    }

    public function saveMenu(Request $request)
    {
        if ($request->boolean('reset')) {
            SideMenu::resetDefault($request->user()->name);

            return redirect()->route('settings.menu')->with('status', 'The default side menu is back to the original.');
        }
        SideMenu::saveDefault($request->input('order'), $request->input('hidden'), $request->user()->name);

        return redirect()->route('settings.menu')->with('status', 'Default side menu saved.');
    }

    /** Accounts and access for admins without HR Admin Edit; with it, the staff list is in HR Admin. */
    public function staff(Request $request)
    {
        return Hr::isAdmin($request->user()) ? redirect()->route('hr.admin')
            : view('settings.hr', ['page' => 'staff', 'access' => Access::formData(), 'me' => ['id' => $request->user()->id]]);
    }

    /** Work time and Activity types: drawn by public/js/hr.js, like the HR pages. */
    public function hr(Request $request, string $page)
    {
        abort_unless(Hr::isAdmin($request->user()), 403);

        return view('settings.hr', ['page' => $page]);
    }

    /** What keeps a machine from being Rental ready, and the periods (update-112), with the machines each rule holds now. */
    public function service()
    {
        $today = CarbonImmutable::today();

        return view('settings.service', [
            'held' => Availability::check($today, $today, null, null, 'own_fleet')->whereNotNull('block')->groupBy('block'),
        ]);
    }

    public function saveService(Request $request)
    {
        $data = $request->validate([
            'pdi_days' => ['nullable', 'integer', 'min:1', 'max:'.ReadyRules::MAX_PDI_DAYS],
            'pm_months' => [Rule::requiredIf(ReadyRules::pmMonthsAdjustable()), 'integer', 'min:1', 'max:'.ReadyRules::MAX_PM_MONTHS],
            'ri_copy_days' => ['sometimes', 'required', 'integer', 'min:0', 'max:'.ReadyRules::MAX_RI_COPY_DAYS],
        ], [
            'pdi_days.*' => 'PDI: enter 1 to '.ReadyRules::MAX_PDI_DAYS.' days, or leave it empty if a PDI does not expire.',
            'pm_months.*' => 'PM: enter 1 to '.ReadyRules::MAX_PM_MONTHS.' months.',
            'ri_copy_days.*' => 'RI checklist: enter 0 to '.ReadyRules::MAX_RI_COPY_DAYS.' days. 0 = only on the day of the RI.',
        ]);
        $on = [];
        foreach (ReadyRules::RULES as $rule => $_) {
            $on[$rule] = $request->boolean("on.$rule");
        }
        $changes = ReadyRules::save($on, isset($data['pdi_days']) ? (int) $data['pdi_days'] : null, isset($data['pm_months']) ? (int) $data['pm_months'] : null, $request->user()->name,
            isset($data['ri_copy_days']) ? (int) $data['ri_copy_days'] : null);
        if ($changes) {
            Hr::audit((int) $request->user()->id, 'ready_rules', 'settings', null, implode(', ', $changes));
        }

        return redirect()->route('settings.service')->with('status', $changes ? 'Saved. '.implode('. ', $changes).'.' : 'Nothing was changed.');
    }

    /** Email notifications (update-84): every email the app sends, on or off, and who gets it. */
    public function emails()
    {
        $staff = Staff::where('active', true)->whereNotNull('email')->orderBy('name')->get(['name', 'email']);
        $names = [];
        foreach (array_unique(array_merge(...array_column(EmailNotices::KINDS, 3))) as $group) {
            $names[$group] = EmailNotices::members($group)->pluck('name')->all();
        }

        return view('settings.emails', ['kinds' => collect(EmailNotices::KINDS)->groupBy(fn ($k) => $k[0], true), 'names' => $names,
            'staff' => $staff->mapWithKeys(fn ($s) => [strtolower($s->email) => $s->name])]);
    }

    public function saveEmails(Request $request)
    {
        $request->validate(['e' => ['required', 'array'], 'e.*.to' => ['nullable', 'string', 'max:2000']]);
        $rows = $errors = [];
        foreach (EmailNotices::KINDS as $kind => [, $name, , $groups]) {
            $in = $request->input("e.$kind");
            if (! is_array($in)) {
                continue; // not on the page that was sent
            }
            $to = Settings::emails($in['to'] ?? null);
            $group = $in['default'] ?? null;
            $on = (bool) ($in['on'] ?? false);
            $bad = array_filter($to, fn ($e) => ! filter_var($e, FILTER_VALIDATE_EMAIL));
            if (! in_array($group, $groups, true)) {
                $errors["e.$kind.to"] = $name.': choose the default recipient.';
            } elseif ($bad) {
                $errors["e.$kind.to"] = $name.': "'.reset($bad).'" is not a valid email address.';
            } elseif (count($to) > 30) {
                $errors["e.$kind.to"] = $name.': at most 30 extra recipients.';
            } elseif ($on && $group === 'none' && ! $to) {
                $errors["e.$kind.to"] = $name.': add at least one recipient, or switch it off.';
            }
            $rows[$kind] = [$on, $group, $to];
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $changed = [];
        foreach ($rows as $kind => [$on, $group, $to]) {
            if ([$on, $group, $to] !== [EmailNotices::enabled($kind), EmailNotices::defaultGroup($kind), EmailNotices::extras($kind)]) {
                EmailNotices::save($kind, $on, $group, $to, $request->user()->name);
                $changed[] = EmailNotices::KINDS[$kind][1].' ('.($on ? 'on' : 'off').')';
            }
        }
        if ($changed) {
            Hr::audit((int) $request->user()->id, 'email_settings', 'settings', null, implode(', ', $changed));
        }

        return redirect()->route('settings.emails')->with('status', $changed ? 'Email notifications saved.' : 'Nothing was changed.');
    }

    /** Sends one now, only to the admin who asks. The form comes along, so changes not saved yet stay on the page. */
    public function testEmail(Request $request, string $kind)
    {
        $me = $request->user();
        if (EmailNotices::needsAccounts($kind) && ! Access::allows($me, 'accounts')) {
            return back()->withInput()->with('error', 'This email goes only to people with Accounts access.');
        }
        try {
            match ($kind) {
                'invoice_daily' => DailySummary::send($me->email),
                'invoice_monthly' => MonthlySummary::send(null, $me->email),
                default => EmailNotices::test($kind, $me),
            };
        } catch (\Throwable $e) {
            report($e);

            return back()->withInput()->with('error', 'The email could not be sent right now. Please try again later.');
        }

        return back()->withInput()->with('status', 'Test of "'.EmailNotices::KINDS[$kind][1].'" sent to you at '.$me->email.'. Changes on this page still need Save.');
    }
}
