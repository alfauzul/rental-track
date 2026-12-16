<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** Admin settings kept in the app_settings table (name => text value). */
class Settings
{
    /** @var array<string, ?string>|null */
    private static ?array $cache = null;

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
