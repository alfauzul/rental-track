<?php

namespace App\Support;

use App\Models\Staff;

/**
 * Which columns a person sees in a table (update-150). A person's own choice is in staff.table_columns, as JSON
 * {"<table>": [keys of hidden columns]}. A table not in there = the start set of the person's role, also when the role changes.
 * Hidden columns are saved, not shown ones, so a column added in a later update shows for everyone.
 * This is display only, never access.
 *
 * To give another table the picker: add it here, put <x-column-picker> on its page, and wrap each th / td in a
 * check on TableColumns::shown().
 */
class TableColumns
{
    /**
     * page = route name of the page with the table; columns = key => name, in table order; locked = always shown;
     * start = role => columns hidden until the person makes their own choice (other roles start with every column).
     */
    public const TABLES = [
        'fleet' => [
            'page' => 'fleet',
            'columns' => ['unit' => 'Unit', 'model' => 'Model', 'category' => 'Category', 'type' => 'Type', 'owner' => 'Ownership', 'status' => 'Status',
                'depot' => 'Depot', 'hours' => 'Hourmeter', 'pma' => 'PMA expiry', 'pm' => 'Next PM'],
            'locked' => ['unit'],
            // zul 29 Dec: Sales has no use for Next PM, Ownership and Hourmeter; Service wants all; Logistics is after the Depot.
            'start' => [
                'sales' => ['owner', 'hours', 'pm'],
                'logistics' => ['category', 'type', 'owner', 'hours', 'pma', 'pm'],
            ],
        ],
    ];

    /** @return list<string> keys of the columns to show */
    public static function shown(Staff $staff, string $table): array
    {
        $hidden = self::saved($staff)[$table] ?? self::TABLES[$table]['start'][$staff->role] ?? [];

        return array_values(array_diff(array_keys(self::TABLES[$table]['columns']), array_diff((array) $hidden, self::TABLES[$table]['locked'])));
    }

    /** True when the person made their own choice for this table. */
    public static function isOwn(Staff $staff, string $table): bool
    {
        return isset(self::saved($staff)[$table]);
    }

    /** $show = keys ticked by the person; null = back to the start set of their role. */
    public static function save(Staff $staff, string $table, ?array $show): void
    {
        $all = self::saved($staff);
        unset($all[$table]);
        if ($show !== null) {
            $all[$table] = array_values(array_diff(array_keys(self::TABLES[$table]['columns']), $show, self::TABLES[$table]['locked']));
        }
        $staff->forceFill(['table_columns' => $all ? json_encode($all) : null])->save();
    }

    private static function saved(Staff $staff): array
    {
        $saved = json_decode((string) ($staff->table_columns ?? ''), true);

        return is_array($saved) ? $saved : [];
    }
}
