<?php

namespace App\Support;

use App\Hr\Hr;
use App\Models\Staff;
use Illuminate\Support\Facades\Gate;

/**
 * The side menu on the computer: Admin sets the default for everyone, and each person can make their own (update-91).
 * standard() is every item, in the order it was built. A saved menu is JSON {"order": [keys, top to bottom], "hidden": [keys]}:
 * the default in app_settings (DEFAULT_SETTING), a person's own in staff.side_menu. NULL there = follow the default, also
 * when it changes later. Hiding is display only, never access: a person only ever gets items their access allows.
 * An item added in a later update is in no saved list, so it shows at its standard place.
 */
class SideMenu
{
    /** Always shown: Home, All services (it leads to hidden pages) and Settings. */
    public const LOCKED = ['home', 'services', 'settings'];

    public const DEFAULT_SETTING = 'side_menu_default';

    /**
     * The menu in standard order, as far as this person's access goes (null = every item, for setting the default). An item is a page (key = route name) or a group with pages under it.
     *
     * @return list<array{key:string, label:string, icon:?string, tip:string, match:list<string>, children:list<array>}>
     */
    public static function standard(?Staff $staff): array
    {
        $gate = $staff ? Gate::forUser($staff) : null;
        $can = fn (string $modules) => ! $gate || $gate->allows('module', [$modules]);
        $accounts = $can('accounts');
        $moves = $can('master|move');
        $hr = ! $staff || Hr::isMember($staff);

        $items = array_values(array_filter([
            self::page('home', 'Home', 'home', 'Fleet numbers, today\'s work and your favourites.'),
            self::page('rental', 'Rental', 'rental', 'All rental jobs. Add, edit and follow each job.'),
            self::page('schedule', 'Schedule', 'cal', 'See which machines are booked, and when.'),
            self::page('fleet', 'Fleet', 'fleet', 'All machines with their details, status and documents.'),
            self::page('mob', 'MOB', 'mob', 'Machines to deliver to site.'),
            self::page('demob', 'DEMOB', 'demob', 'Machines to collect from site.'),
            self::page('services', 'All services', 'more', 'Every page of the app in one place.'),
            $can('rental|accounts') ? self::page('mmhe', 'MMHE', 'ship', 'MMHE jobs and the steps to finish before invoicing.') : null,
            $can('service') ? self::group('group.service', 'Service', 'service', 'Service calls, PM, inspections and workshop tasks.', ['service', 'service.*'], [
                self::page('service', 'Overview', null, 'Service numbers at a glance and the latest open calls.', ['service']),
                self::page('service.calls', 'Service Call', null, 'Breakdowns and issues reported by clients.', ['service.calls*']),
                self::page('service.pma', 'PMA', null, 'PMA expiry dates and machines to renew.', ['service.pma']),
                self::page('service.new', '+PM (new job)', null, 'Start a new PM, PDI or receiving inspection report.', ['service.new', 'service.reports.create']),
                self::page('service.reports', 'PM reports', null, 'PM, PDI and receiving inspection reports.', ['service.reports', 'service.reports.show']),
                self::page('service.due', 'Service Due', null, 'Machines with PM overdue or due soon.', ['service.due']),
                self::page('service.tasks', 'Workshop tasks', null, 'Repair and maintenance work at the workshop.', ['service.tasks*']),
            ]) : null,
            // Backcharge has its own access level: without Accounts the group is named after it, so Accounts never shows (update-126).
            self::group('group.accounts', $accounts ? 'Accounts' : 'Backcharge', $accounts ? 'invoice' : 'back', $accounts ? 'Invoices, payments, credit notes and backcharges.' : 'Extra charges billed to clients.', ['accounts', 'accounts.*', 'credit-notes', 'payments', 'back-charges'], [
                $accounts ? self::page('accounts', 'Invoices', null, 'Invoices to issue and invoices already issued.') : null,
                $accounts ? self::page('credit-notes', 'Credit Notes', null, 'Credit for days not used after an early end date.', ['credit-notes']) : null,
                $accounts ? self::page('payments', 'Payments', null, 'Payments received from clients.', ['payments']) : null,
                $can('back_charge') ? self::page('back-charges', 'Backcharge', null, 'Extra charges billed to clients.', ['back-charges']) : null,
            ]),
            self::group('group.master', 'Clients & transport', 'client', 'Client, driver and vehicle records.', ['clients', 'clients.*', 'drivers', 'drivers.*', 'vehicles', 'vehicles.*'], [
                $can('master|rental') ? self::page('clients', 'Clients', null, 'Client companies and their details.') : null,
                $moves ? self::page('drivers', 'Drivers', null, 'Drivers who deliver and collect machines.') : null,
                $moves ? self::page('vehicles', 'Vehicles', null, 'Lorries and their details.') : null,
            ]),
            $hr ? self::group('group.hr', 'HR', 'hr', 'Leave, time off, timesheets and attendance.', ['hr', 'hr.*'], [
                self::page('hr', 'Dashboard', null, 'Your HR summary for today.', ['hr']),
                self::page('hr.leave', 'Leave', null, 'Apply for leave and check your balance.', ['hr.leave']),
                self::page('hr.schedule', 'Leave schedule', null, 'See who is on leave, and when.', ['hr.schedule']),
                self::page('hr.timeoff', 'Time Off', null, 'Apply for time off and see your requests.', ['hr.timeoff']),
                ! $staff || Hr::opensTimesheets($staff) ? self::page('hr.timesheet', 'Timesheet', null, 'Timesheets by month with their approval status.', ['hr.timesheet']) : null,
                self::page('hr.attendance', 'Attendance', null, 'Clock in, clock out and see this month\'s records.', ['hr.attendance']),
                ! $staff || Hr::isBoss($staff) ? self::page('hr.approvals', 'Approvals', null, 'Requests waiting for your decision.', ['hr.approvals']) : null,
                ! $staff || Hr::seesAdmin($staff) ? self::page('hr.admin', 'HR Admin', null, 'Staff records, monthly summary and HR reports.', ['hr.admin']) : null,
            ]) : null,
            $can('reports') && $accounts ? self::page('analysis', 'Analysis', 'chart', 'Machine utilization, rental income and rental rates.', ['analysis', 'rates*']) : null,
            ! $staff || Settings::pages($staff) ? self::page('settings', 'Settings', 'settings', 'App settings.', ['settings*']) : null,
            self::page('notifications', 'Notifications', 'bell', 'Your alerts, and which ones you want to get.', ['notifications*']),
            self::page('profile', 'Profile', 'user', 'Your phone, email, photo and password.', ['profile', 'password.*']),
        ]));

        return $staff ? self::openOnly($staff, $items) : $items;
    }

    /** Leaves out every page the person's access does not open, and groups with no page left (update-126). */
    private static function openOnly(Staff $staff, array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            if ($item['children']) {
                $item['children'] = self::openOnly($staff, $item['children']);
                if ($item['children']) {
                    $out[] = $item;
                }
            } elseif (Shortcuts::canOpen($staff, $item['key'])) {
                $out[] = $item;
            }
        }

        return $out;
    }

    /** Everything this person could show, in their order, each with 'shown' true or false. Null = the default menu itself. */
    public static function editable(?Staff $staff): array
    {
        return self::arrange(self::standard($staff), ($staff ? self::own($staff) : null) ?? self::default());
    }

    /** True when the person made their own menu, so changes to the default do not reach them. */
    public static function isOwn(Staff $staff): bool
    {
        return self::own($staff) !== null;
    }

    private static function arrange(array $items, array $saved): array
    {
        $hidden = array_diff($saved['hidden'], self::LOCKED);
        $apply = function (array $items) use (&$apply, $saved, $hidden) {
            return array_map(fn ($i) => ['shown' => ! in_array($i['key'], $hidden, true), 'children' => $apply($i['children'])] + $i, self::sort($items, $saved['order']));
        };

        return $apply($items);
    }

    /** The menu to show. A group with nothing left in it goes too. */
    public static function for(Staff $staff): array
    {
        $out = [];
        foreach (self::editable($staff) as $item) {
            $isGroup = $item['children'] !== [];
            $item['children'] = array_values(array_filter($item['children'], fn ($c) => $c['shown']));
            if ($item['shown'] && (! $isGroup || $item['children'])) {
                $out[] = $item;
            }
        }

        return $out;
    }

    /** Saves the person's own menu. One that is the same as the default is not kept as their own, so they go on following it. */
    public static function saveOwn(Staff $staff, mixed $order, mixed $hidden): void
    {
        $items = self::standard($staff);
        $menu = self::clean($items, $order, $hidden);
        $same = self::arrange($items, $menu) === self::arrange($items, self::default());
        $staff->forceFill(['side_menu' => $same ? null : json_encode($menu)])->save();
    }

    public static function resetOwn(Staff $staff): void
    {
        $staff->forceFill(['side_menu' => null])->save();
    }

    public static function saveDefault(mixed $order, mixed $hidden, string $by): void
    {
        Settings::set(self::DEFAULT_SETTING, json_encode(self::clean(self::standard(null), $order, $hidden)), $by);
    }

    public static function resetDefault(string $by): void
    {
        Settings::set(self::DEFAULT_SETTING, null, $by);
    }

    /** What to store: known keys once each, locked ones never hidden. */
    private static function clean(array $items, mixed $order, mixed $hidden): array
    {
        $known = [];
        foreach ($items as $item) {
            array_push($known, $item['key'], ...array_column($item['children'], 'key'));
        }
        $keep = fn ($keys) => array_values(array_unique(array_filter(is_array($keys) ? $keys : [], fn ($k) => is_string($k) && in_array($k, $known, true))));

        return ['order' => $keep($order), 'hidden' => array_values(array_diff($keep($hidden), self::LOCKED))];
    }

    /** @return array{order:list<string>, hidden:list<string>}|null */
    private static function own(Staff $staff): ?array
    {
        return self::read($staff->side_menu ?? null);
    }

    /** @return array{order:list<string>, hidden:list<string>} */
    private static function default(): array
    {
        return self::read(Settings::get(self::DEFAULT_SETTING)) ?? ['order' => [], 'hidden' => []];
    }

    private static function read(?string $json): ?array
    {
        $saved = json_decode((string) $json, true);
        if (! is_array($saved)) {
            return null;
        }
        $list = fn ($k) => is_array($saved[$k] ?? null) ? array_values(array_filter($saved[$k], 'is_string')) : [];

        return ['order' => $list('order'), 'hidden' => $list('hidden')];
    }

    /** Saved order first; an item the person never saw goes right after the one before it in the standard menu. */
    private static function sort(array $items, array $order): array
    {
        $byKey = array_column($items, null, 'key');
        $keys = array_values(array_filter($order, fn ($k) => isset($byKey[$k])));
        $before = null;
        foreach (array_keys($byKey) as $key) {
            if (! in_array($key, $keys, true)) {
                array_splice($keys, $before === null ? 0 : array_search($before, $keys, true) + 1, 0, [$key]);
            }
            $before = $key;
        }

        return array_map(fn ($k) => $byKey[$k], $keys);
    }

    private static function page(string $route, string $label, ?string $icon, string $tip, ?array $match = null): array
    {
        return ['key' => $route, 'label' => $label, 'icon' => $icon, 'tip' => $tip, 'match' => $match ?? [$route, $route.'.*'], 'children' => []];
    }

    /** Null when the person can open none of its pages. */
    private static function group(string $key, string $label, string $icon, string $tip, array $match, array $children): ?array
    {
        $children = array_values(array_filter($children));

        return $children ? ['key' => $key, 'label' => $label, 'icon' => $icon, 'tip' => $tip, 'match' => $match, 'children' => $children] : null;
    }
}
