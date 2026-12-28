<?php

namespace App\Support;

use App\Hr\Hr;
use App\Models\Staff;
use Illuminate\Support\Facades\Route;

/**
 * The shortcut tiles on "All services", and each person's own pick of them for "My favourites" on Home (update-63).
 * A favourite is saved by its key in staff.home_favourites (JSON list, in the person's order).
 * The "More" tile is not a favourite: Home always shows it last, so every page stays one tap away.
 */
class Shortcuts
{
    /** Most favourites a person can pick (plus "More" = three rows of four). */
    public const MAX = 11;

    /** Access answers already worked out in this request. */
    private static array $allowed = [];

    /** What Home showed before favourites could be changed. */
    public const DEFAULT = ['rental', 'mob', 'demob', 'service_call', 'invoice', 'schedule', 'service', 'hr'];

    /** group => key => [label, icon, route name or [route name, params] or null for "coming soon"] */
    public const GROUPS = [
        'Operations' => [
            'rental' => ['Rental', 'rental', 'rental'],
            'new_job' => ['Add New Job', 'add', 'rental.create'],
            'mob' => ['MOB', 'mob', 'mob'],
            'demob' => ['DEMOB', 'demob', 'demob'],
            'schedule' => ['Schedule', 'cal', 'schedule'],
            'transfer' => ['Location Transfer', 'transfer', null],
        ],
        'Service' => [
            'service' => ['Service', 'service', 'service'],
            'service_call' => ['Service Call', 'call', 'service.calls'],
            'pm_reports' => ['PM Reports', 'report', ['service.reports', ['kind' => 'all']]],
            'pm_due' => ['PM due', 'pm', 'service.due'],
            'pdi' => ['PDI', 'pdi', ['service.reports', ['kind' => 'pdi']]],
            'ri' => ['RI', 'ri', ['service.reports', ['kind' => 'receiving']]],
            'pma' => ['PMA', 'pma', ['fleet', ['sort' => 'pma']]],
        ],
        'Accounts' => [
            'invoice' => ['Invoice', 'invoice', 'accounts'],
            'credit_note' => ['Credit Note', 'cn', 'credit-notes'],
            'payments' => ['Payments', 'pay', 'payments'],
            'back_charge' => ['Back Charge', 'back', 'back-charges'],
            'rental_rate' => ['Rental Rate', 'rate', 'rates'],
        ],
        'HR' => [
            'hr' => ['HR', 'hr', 'hr'],
            'hr_leave' => ['Leave', 'cal', 'hr.leave'],
            'hr_schedule' => ['Leave schedule', 'cal', 'hr.schedule'],
            'hr_timeoff' => ['Time Off', 'hourglass', 'hr.timeoff'],
            'hr_timesheet' => ['Timesheet', 'clock', 'hr.timesheet'],
            'hr_attendance' => ['Attendance', 'pin', 'hr.attendance'],
        ],
        'Master data' => [
            'fleet' => ['Fleet', 'fleet', 'fleet'],
            'client' => ['Client', 'client', 'clients'],
            'driver' => ['Driver', 'driver', 'drivers'],
            'vehicle' => ['Vehicle', 'vehicle', 'vehicles'],
        ],
        'MMHE' => [
            'mmhe' => ['MMHE', 'ship', 'mmhe'],
            'epass' => ['Machine E-Pass', 'pass', 'fleet.epass'],
        ],
        'Reports' => [
            'analysis' => ['Analysis', 'chart', 'analysis'],
            'download' => ['Download', 'down', null],
        ],
        'Settings' => [
            'settings' => ['Settings', 'settings', 'settings'],
        ],
    ];

    /** @return array<string, array{label:string, icon:string, href:string, group:string, route:?string}> every tile, by key */
    public static function all(): array
    {
        $out = [];
        foreach (self::GROUPS as $group => $tiles) {
            foreach ($tiles as $key => [$label, $icon, $route]) {
                [$name, $params] = is_array($route) ? $route : [$route, []];
                $out[$key] = [
                    'label' => $label, 'icon' => $icon, 'group' => $group, 'route' => $name,
                    'href' => $name ? route($name, $params) : route('soon'),
                ];
            }
        }

        return $out;
    }

    /** Tiles this person may pick: working pages only, and only pages their access level opens. */
    public static function choices(Staff $staff): array
    {
        return array_filter(self::all(), fn ($t) => $t['route'] && self::canOpen($staff, $t['route']));
    }

    /** @return list<string> the person's favourite keys, in order (the default set until they change it) */
    public static function keysFor(Staff $staff): array
    {
        $saved = json_decode((string) ($staff->home_favourites ?? ''), true);

        return is_array($saved) ? array_values(array_filter($saved, 'is_string')) : self::DEFAULT;
    }

    /** The tiles to show on Home, in the person's order, skipping any they can no longer open. */
    public static function favouritesFor(Staff $staff): array
    {
        $choices = self::choices($staff);

        return array_values(array_filter(array_map(fn ($k) => $choices[$k] ?? null, self::keysFor($staff))));
    }

    /** Keep known, allowed keys once each, in the given order, up to MAX. */
    public static function clean(Staff $staff, array $keys): array
    {
        $choices = self::choices($staff);
        $keys = array_values(array_unique(array_filter($keys, fn ($k) => is_string($k) && isset($choices[$k]))));

        return array_slice($keys, 0, self::MAX);
    }

    /** True when the route's own "module:" guards let this person in. */
    public static function canOpen(Staff $staff, string $routeName): bool
    {
        $route = Route::getRoutes()->getByName($routeName);
        if (! $route) {
            return false;
        }
        if (str_starts_with($route->uri(), 'hr') && ! Hr::isMember($staff)) {
            return false;
        }
        if ($routeName === 'settings' && ! Settings::pages($staff)) {
            return false;
        }
        if ($routeName === 'hr.timesheet' && ! Hr::opensTimesheets($staff)) {
            return false;
        }
        foreach ($route->gatherMiddleware() as $m) {
            if (is_string($m) && str_starts_with($m, 'module:')) {
                $args = explode(',', substr($m, 7));
                $memo = $staff->id.'|'.$m;
                self::$allowed[$memo] ??= Access::allows($staff, $args[0], $args[1] ?? 'view');
                if (! self::$allowed[$memo]) {
                    return false;
                }
            }
        }

        return true;
    }
}
