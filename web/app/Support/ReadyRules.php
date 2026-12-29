<?php

namespace App\Support;

/**
 * What keeps a machine from being Rental ready, and for how long: Settings > Service (zul 28 Dec, update-112).
 * Kept in app_settings. A rule never saved has its default, which is how the app worked before the page existed.
 */
class ReadyRules
{
    /**
     * In the order Availability checks them, so a machine is held by the first one that applies.
     *
     * @var array<string, array{0: string, 1: string, 2: bool}> rule => [name, explanation, on by default]
     */
    public const RULES = [
        'demob' => ['DEMOB not done', 'A rental past its end date stays On rental until its DEMOB is marked done. Off: the machine is free the day after the end date.', true],
        'task' => ['Open workshop task', 'In service until every workshop task on the machine is done.', true],
        'call' => ['Open service call', 'In service until every service call on the machine is closed.', false],
        'ri' => ['Receiving inspection (RI)', 'After the DEMOB, the machine needs a completed RI dated on or after the DEMOB.', true],
        'pdi' => ['Pre-delivery inspection (PDI)', 'The machine needs a completed PDI dated on or after its DEMOB and RI.', true],
        'pm' => ['PM overdue', 'In service until the quarterly PM is done. Off: still marked "PM overdue", but it can be Rental ready.', true],
    ];

    public const PDI_DAYS = 7;

    public const PM_MONTHS = 3;

    /** Days after an RI that its checklist can still be copied into a PDI (App\Support\RiCopy). */
    public const RI_COPY_DAYS = 7;

    public const MAX_RI_COPY_DAYS = 90;

    public const MAX_PDI_DAYS = 365;

    public const MAX_PM_MONTHS = 24;

    /** Also read by the database view machine_service_due, which works out every "next PM due". */
    public const PM_SETTING = 'pm_months';

    public static function on(string $rule): bool
    {
        return (bool) (Settings::get('ready_'.$rule) ?? self::RULES[$rule][2]);
    }

    /** Days a PDI stays valid, or null when it does not expire. */
    public static function pdiDays(): ?int
    {
        return ((int) (Settings::get('ready_pdi_days') ?? self::PDI_DAYS)) ?: null;
    }

    /** 0 = only on the day of the RI. */
    public static function riCopyDays(): int
    {
        return (int) (Settings::get('ri_copy_days') ?? self::RI_COPY_DAYS);
    }

    /** Months from one quarterly PM to the next. */
    public static function pmMonths(): int
    {
        return ((int) Settings::get(self::PM_SETTING)) ?: self::PM_MONTHS;
    }

    /** False until the SQL of update-112 has run: before that, the view always counts 3 months. */
    public static function pmMonthsAdjustable(): bool
    {
        return Settings::get(self::PM_SETTING) !== null;
    }

    /**
     * Saves what differs from now, and says what that was ("PDI valid for: 7 days to 14 days").
     *
     * @param  array<string, bool>  $on  rule => on or off
     * @return list<string>
     */
    public static function save(array $on, ?int $pdiDays, ?int $pmMonths, string $by, ?int $riCopyDays = null): array
    {
        $changes = [];
        foreach (self::RULES as $rule => [$name]) {
            if ($on[$rule] !== self::on($rule)) {
                Settings::set('ready_'.$rule, $on[$rule] ? '1' : '0', $by);
                $changes[] = $name.': '.($on[$rule] ? 'on' : 'off');
            }
        }
        if ($pdiDays !== self::pdiDays()) {
            $text = fn (?int $d) => $d ? self::count($d, 'day') : 'no limit';
            $changes[] = 'PDI valid for: '.$text(self::pdiDays()).' to '.$text($pdiDays);
            Settings::set('ready_pdi_days', (string) (int) $pdiDays, $by);
        }
        if ($pmMonths && self::pmMonthsAdjustable() && $pmMonths !== self::pmMonths()) {
            $changes[] = 'PM due every: '.self::count(self::pmMonths(), 'month').' to '.self::count($pmMonths, 'month');
            Settings::set(self::PM_SETTING, (string) $pmMonths, $by);
        }
        if ($riCopyDays !== null && $riCopyDays !== self::riCopyDays()) {
            $text = fn (int $d) => $d ? self::count($d, 'day') : 'same day only';
            $changes[] = 'RI checklist can be copied to a PDI for: '.$text(self::riCopyDays()).' to '.$text($riCopyDays);
            Settings::set('ri_copy_days', (string) $riCopyDays, $by);
        }

        return $changes;
    }

    /** "1 day", "7 days". */
    public static function count(int $n, string $unit): string
    {
        return $n.' '.$unit.($n === 1 ? '' : 's');
    }
}
