<?php

namespace App\Support;

use App\Models\Staff;
use Illuminate\Routing\Route as AppRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

/**
 * Access levels: each person has a role, and each role has a default level (none, view or edit)
 * for every module. An admin can override single modules for a person (table staff_access).
 */
class Access
{
    public const MODULES = [
        'rental' => ['name' => 'Rental jobs', 'hint' => 'Jobs, dates, sites, remarks'],
        'move' => ['name' => 'MOB and DEMOB', 'hint' => 'Transport, hourmeter. Anyone with Service can also mark done or undo'],
        'service' => ['name' => 'Service', 'hint' => 'Service calls, PM, PMA, and marking MOB/DEMOB done. Anyone can add a service call'],
        'accounts' => ['name' => 'Accounts', 'hint' => 'Invoice, payment, CN. Also needed to see any rate or amount in the app'],
        'back_charge' => ['name' => 'Back charge', 'hint' => 'Charges to clients (amounts need Accounts)'],
        'master' => ['name' => 'Master data', 'hint' => 'Fleet, clients, drivers'],
        'reports' => ['name' => 'Reports', 'hint' => 'Analysis, Rental Rate (both also need Accounts)'],
        'hr_admin' => ['name' => 'HR Admin', 'hint' => 'Everyone\'s leave, timesheets, HR settings'],
    ];

    /** Modules a role never fills in: they are only set by hand, person by person. */
    public const BY_HAND = ['hr_admin'];

    public const ROLES = [
        'admin' => 'Admin',
        'sales' => 'Sales',
        'accounts' => 'Accounts',
        'logistics' => 'Logistics',
        'service' => 'Service',
        'view_only' => 'View only',
    ];

    public const LEVELS = ['none' => 'None', 'view' => 'View', 'edit' => 'Edit'];

    private const RANK = ['none' => 0, 'view' => 1, 'edit' => 2];

    /** @return array<string, array<string, string>> role => module => level */
    public static function roleDefaults(): array
    {
        $out = [];
        foreach (array_keys(self::ROLES) as $role) {
            $out[$role] = array_fill_keys(array_keys(self::MODULES), 'none');
        }
        foreach (DB::table('role_defaults')->get() as $d) {
            $out[$d->role][$d->module] = $d->level;
        }

        return $out;
    }

    /** @return array<string, string> module => level, after the person's overrides */
    public static function levelsFor(Staff $staff): array
    {
        $levels = self::roleDefaults()[$staff->role] ?? array_fill_keys(array_keys(self::MODULES), 'none');
        foreach (DB::table('staff_access')->where('staff_id', $staff->id)->get() as $o) {
            $levels[$o->module] = $o->level;
        }

        return $levels;
    }

    /** $module may list several modules, e.g. 'master|rental': any one of them at $level is enough. */
    public static function allows(Staff $staff, string $module, string $level = 'view'): bool
    {
        $levels = self::levelsFor($staff);
        foreach (explode('|', $module) as $m) {
            if (self::RANK[$levels[$m] ?? 'none'] >= self::RANK[$level]) {
                return true;
            }
        }

        return false;
    }

    /**
     * Marking a MOB or DEMOB done, and undoing it: MOB/DEMOB Edit, or any Service access, View or Edit, because the
     * service team moves the machines too (zul 28 Dec, update-114). The transporter still needs MOB/DEMOB Edit.
     */
    public static function canMarkMoves(Staff $staff): bool
    {
        return self::allows($staff, 'move', 'edit') || self::allows($staff, 'service');
    }

    /**
     * Reopening a completed service report: admins, and Service Supervisors (zul 29 Dec, update-144). A Service Supervisor
     * has the Service role with Service Edit, and Supervisor as HR role on their staff form.
     */
    public static function canReopenReports(Staff $staff): bool
    {
        return $staff->isAdmin() || self::isServiceSupervisor($staff);
    }

    /** Admins and Service Supervisors upload the file of the attendance clock (zul 29 Dec, update-152). */
    public static function canUploadClock(Staff $staff): bool
    {
        return $staff->isAdmin() || self::isServiceSupervisor($staff);
    }

    /** Service Supervisor = role Service with Edit on Service, and Supervisor as HR role (update-144). */
    public static function isServiceSupervisor(Staff $staff): bool
    {
        return $staff->role === 'service' && self::allows($staff, 'service', 'edit')
            && DB::table('hr_profiles')->where('staff_id', $staff->id)->value('role') === 'supervisor';
    }

    /** True when the page's own guards ("module:" and "can:") let this person in. Buttons, icons and links ask this, so they never lead to a closed page (update-126). */
    public static function opens(?Staff $staff, string $routeName): bool
    {
        $route = Route::getRoutes()->getByName($routeName);

        return $staff && $route && self::opensRoute($staff, $route);
    }

    public static function opensRoute(Staff $staff, AppRoute $route): bool
    {
        foreach ($route->gatherMiddleware() as $guard) {
            if (! is_string($guard) || ! preg_match('/^(module|can):(.+)$/', $guard, $g)) {
                continue;
            }
            // Kept for this request only: a page asks the same thing for every row.
            $known = request()->attributes;
            $key = 'opens:'.$staff->id.'|'.$guard;
            if (! $known->has($key)) {
                $known->set($key, $g[1] === 'can' ? Gate::forUser($staff)->allows($g[2]) : self::allows($staff, ...explode(',', $g[2])));
            }
            if (! $known->get($key)) {
                return false;
            }
        }

        return true;
    }

    /**
     * For the Blade directives @href and @rowhref: the link attribute, or nothing when the person cannot open the page.
     * An <a> without href is plain text, so the name or number still reads but cannot be tapped.
     */
    public static function link(string $attribute, string $routeName, mixed $params = []): string
    {
        return self::opens(auth()->user(), $routeName) ? $attribute.'="'.e(route($routeName, $params)).'"' : '';
    }

    /** The modules a role fills in, so everything but BY_HAND. @return array<string, array{name: string, hint: string}> */
    public static function roleModules(): array
    {
        return array_diff_key(self::MODULES, array_flip(self::BY_HAND));
    }

    /** What the staff form needs to show access levels. */
    public static function formData(): array
    {
        return ['roles' => self::ROLES, 'levels' => self::LEVELS, 'defaults' => self::roleDefaults(), 'modules' => array_map(fn ($m) => $m['name'], self::roleModules())];
    }

    /**
     * Changes what a role gives by default (Settings > Access level, update-82). People of that role on the default
     * follow it. People with custom access keep exactly what they have, so their unset modules are written down first.
     */
    public static function saveDefaults(string $role, array $levels): void
    {
        $old = self::roleDefaults()[$role];
        $modules = array_keys(self::roleModules());
        DB::transaction(function () use ($role, $levels, $old, $modules) {
            $custom = DB::table('staff_access')->join('staff', 'staff.id', '=', 'staff_access.staff_id')
                ->where('staff.role', $role)->whereIn('module', $modules)->distinct()->pluck('staff_id');
            foreach ($custom as $id) {
                DB::table('staff_access')->insertOrIgnore(array_map(fn ($m) => ['staff_id' => $id, 'module' => $m, 'level' => $old[$m]], $modules));
            }
            foreach ($modules as $m) {
                if (isset(self::LEVELS[$levels[$m] ?? ''])) {
                    DB::table('role_defaults')->updateOrInsert(['role' => $role, 'module' => $m], ['level' => $levels[$m]]);
                }
            }
        });
    }

    /** Save a role and keep only the module levels that differ from that role's defaults. */
    public static function save(Staff $staff, string $role, array $levels): void
    {
        $defaults = self::roleDefaults()[$role];
        $before = self::levelsFor($staff);
        DB::transaction(function () use ($staff, $role, $levels, $defaults, $before) {
            $staff->forceFill(['role' => $role])->save();
            DB::table('staff_access')->where('staff_id', $staff->id)->delete();
            foreach (self::MODULES as $module => $_) {
                $level = $levels[$module] ?? (in_array($module, self::BY_HAND, true) ? $before : $defaults)[$module];
                if (isset(self::LEVELS[$level]) && $level !== $defaults[$module]) {
                    DB::table('staff_access')->insert(['staff_id' => $staff->id, 'module' => $module, 'level' => $level]);
                }
            }
        });
    }
}
