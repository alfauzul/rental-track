<?php

namespace App\Support;

use App\Hr\Hr;
use App\Models\Staff;
use Illuminate\Support\Facades\DB;

/** Admin settings kept in the app_settings table (name => text value). */
class Settings
{
    /** @var array<string, ?string>|null */
    private static ?array $cache = null;

    /**
     * The sections of the Settings page this person may open (update-82). Work time and activity types belong to HR,
     * so they need Edit on HR Admin; the rest needs the Admin role. Admins without HR Admin Edit manage accounts under
     * Staff here, the others in HR Admin > Staff (update-85). @return array<string, string> route => label
     */
    public static function pages(Staff $staff): array
    {
        return ($staff->isAdmin() ? ['settings.emails' => 'Email notifications', 'settings.access' => 'Access level', 'settings.menu' => 'Side menu', 'settings.cards' => 'Home cards', 'settings.service' => 'Service', 'settings.depots' => 'Depots'] : [])
            + ($staff->isAdmin() && ! Hr::isAdmin($staff) ? ['settings.staff' => 'Staff'] : [])
            + (Hr::isAdmin($staff) ? ['settings.work' => 'Work time', 'settings.activities' => 'Activity types'] : [])
            + ($staff->isAdmin() ? ['settings.drive' => 'Google Drive', 'settings.backup' => 'Backup'] : []);
    }

    public static function get(string $name, ?string $default = null): ?string
    {
        self::$cache ??= DB::table('app_settings')->pluck('value', 'name')->all();

        return array_key_exists($name, self::$cache) ? self::$cache[$name] : $default;
    }

    public static function set(string $name, ?string $value, string $by): void
    {
        DB::table('app_settings')->updateOrInsert(['name' => $name], ['value' => $value, 'updated_by' => $by, 'updated_at' => now()]);
        self::$cache = null;
    }

    public static function flush(): void
    {
        self::$cache = null;
    }

    /** "a@x.com; b@y.com" -> ['a@x.com', 'b@y.com'] (commas also accepted). */
    public static function emails(?string $list): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($e) => strtolower(trim($e)), preg_split('/[;,]/', (string) $list)))));
    }
}
