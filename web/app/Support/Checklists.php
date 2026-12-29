<?php

namespace App\Support;

/**
 * Service report checklists, one per machine type (Service App BL-/SL-Template), shared by PM, PDI, RI and Others.
 *
 * Item keys are the texts stored in checklist_answers.item (the Glide column names), so past reports and new ones
 * read the same way. Function test keys carry their control panel ("Ground Control: Test Horn"); Glide stored them
 * without it, so a past answer is found by the bare label.
 *
 * Maintenance items have a level: 1 = every inspection (PDI / daily), 2 = quarterly (250 / 750 h),
 * 3 = semi-annual (500 h), 4 = annual (1000 h). An item is in a report when its level <= the report's level;
 * the rest print as "-" like the Service App. Receiving inspections have no maintenance section (zul, 19 Dec).
 *
 * AWP (push-around mast lifts, Genie manuals, zul 19 Dec): maintenance = the manual's Checklist A (daily, level 1),
 * B (quarterly / 250 h, level 2) and C (annual / 1000 h, level 4) shown combined, without the A/B/C names, and only
 * the items of that inspection (no "-" rows); PDI and RI both follow the daily inspection (A).
 *
 * Power option (zul, 19 Dec, update-46): boom and scissor lifts are DC (battery) or RT (diesel); AWPs are AC (mains)
 * or DC (battery). Items that only apply to one option (engine, fuel, air filter for RT; batteries for DC AWPs) are
 * left out of the other. A report with no option (Glide reports, older drafts) shows every item.
 *
 * Each item keeps its position in the full list ('idx'): the form names its answers by it, so leaving items out
 * (by PM interval or power option) never shifts an answer onto another item.
 */
class Checklists
{
    public const SECTIONS = [
        'pre_operational' => 'Pre-operational (visual)',
        'function_test' => 'Function test',
        'service_maintenance' => 'Service / maintenance',
    ];

    public const TIRE_TYPES = ['Foam', 'Air', 'Solid'];

    public const PARTS = ['Battery', 'Engine Oil Filter', 'Fuel Filter', 'Air Filter', 'Hydraulic Pressure Filter', 'Hydraulic Return Filter',
        'V-Belt', 'Engine Oil', 'Hyd Oil', 'Drive Hub Oil'];

    /** Battery voltage readings: [max batteries] per machine type. */
    public const MAX_BATTERIES = ['boom_lift' => 24, 'scissor_lift' => 8, 'awp' => 0];

    /** Report no. prefix and PDF title per machine type. */
    public const PREFIX = ['boom_lift' => 'PM-B-', 'scissor_lift' => 'PM-S-', 'awp' => 'PM-AWP-'];

    public const TITLES = ['boom_lift' => 'BOOM LIFTS INSPECTION REPORT', 'scissor_lift' => 'SCISSOR LIFTS INSPECTION REPORT',
        'awp' => 'AWP INSPECTION REPORT'];

    /** Power options per machine type, in the order shown. */
    public const POWER = ['boom_lift' => ['DC', 'RT'], 'scissor_lift' => ['DC', 'RT'], 'awp' => ['AC', 'DC']];

    public const POWER_LABELS = ['DC' => 'DC (battery)', 'RT' => 'RT (diesel)', 'AC' => 'AC (mains power)'];

    /** Items, photo slots and parts that apply to some power options only: type => text or slot => options. */
    private const ONLY = [
        'boom_lift' => [
            'Engine : Oil leak, oil level, radiator fluid level, drive motors, fuel, fasteners, exhaust, air filter, etc' => ['RT'],
            'In-line Fuel Filter & Fuel strainer are clean?' => ['RT'],
            'Fuel Level : More than half tank' => ['RT'],
            'Inspect/Replace Fuel Filter/Water Separator (every 100 hrs)' => ['RT'],
            'Check/Adjust Engine RPM' => ['RT'],
            'Check Exhaust System' => ['RT'],
            'Check Engine Belts' => ['RT'],
            'Check Oil Cooler and Cooling Fins' => ['RT'],
            'Test Engine Idle Select Operation' => ['RT'],
            'Test Fuel Select Operation - Gasoline/LPG Models' => ['RT'],
            'Inspect Fuel and Hydraulic Tank Cap Venting Systems' => ['RT'],
            'Inspect Hydraulic Tank Cap Venting System' => ['DC'],
            'Perform Engine Maintenance' => ['RT'],
            'E1' => ['RT'], 'G2' => ['RT'],
        ],
        'scissor_lift' => [
            'Engine : oil leak, oil level, radiator fluid level, drive motors, fuel, fasteners, exhaust, air filter, etc' => ['RT'],
            'In-line Fuel Filter & Fuel strainer are clean?' => ['RT'],
            'Fuel Level : More than half tank' => ['RT'],
            'Drain the fuel filter/water separator' => ['RT'],
            'Check & adjust fan belt' => ['RT'],
            'Check/Replace fuel filter' => ['RT'],
            'Check/Replace Engine Air Filter Element' => ['RT'],
            'Check & adjust engine RPM (if required)' => ['RT'],
            'Check pressure in each air-filled tire' => ['RT'],
            'Inspect Fuel and Hydraulic Tank Cap Venting System' => ['RT'],
            'Inspect Hydraulic Tank Cap Venting System' => ['DC'],
            'E2' => ['RT'], 'G1' => ['RT'],
        ],
        'awp' => [
            'Battery : Fluid leaks and proper fluid level (add distilled water if needed)' => ['DC'],
            'Battery terminals : Inspect and clean battery terminals and all battery cable connections' => ['DC'],
            'B-1 Batteries' => ['DC'],
            'D1' => ['DC'],
        ],
    ];

    /** Parts that only an engine (RT) machine has; AWPs have none of them. */
    private const ENGINE_PARTS = ['Engine Oil Filter', 'Fuel Filter', 'Air Filter', 'V-Belt', 'Engine Oil'];

    public const TIRE_KEY = 'Tire Type : Foam/Air/Solid';

    public const CCA_KEY = 'Battery CCA';

    /** Photo slots printed on the PDF only when a photo was taken. */
    public const OPTIONAL_PHOTOS = ['awp' => ['F1']];

    /** Photo slots (Glide slot codes kept): code => [group, label]. */
    public const PHOTOS = [
        'boom_lift' => [
            'A1' => ['Tire condition', 'Forward right'], 'A2' => ['Tire condition', 'Forward left'],
            'A3' => ['Tire condition', 'Rear right'], 'A4' => ['Tire condition', 'Rear left'],
            'B1' => ['Machine overall view', 'Side view 1'], 'B2' => ['Machine overall view', 'Side view 2'],
            'C1' => ['Control panel', 'Ground panel'], 'C2' => ['Control panel', 'Platform panel'],
            'D1' => ['Others', 'Prime mover (engine / electric motor)'], 'D2' => ['Others', 'Battery'],
            'E1' => ['Others', 'Fuel tank'], 'E2' => ['Others', 'Pump sieve'],
            'F1' => ['Others', 'Hour meter'], 'G1' => ['Others', 'Hydraulic tank'], 'G2' => ['Others', 'Air filter'],
        ],
        'scissor_lift' => [
            'A1' => ['Tire condition', 'Forward right'], 'A2' => ['Tire condition', 'Forward left'],
            'A3' => ['Tire condition', 'Rear right'], 'A4' => ['Tire condition', 'Rear left'],
            'B1' => ['Machine overall view', 'Side view 1'], 'B2' => ['Machine overall view', 'Side view 2'],
            'C1' => ['Control panel', 'Ground panel'], 'C2' => ['Control panel', 'Platform panel'],
            'D1' => ['Others', 'Battery'], 'D2' => ['Others', 'Hour meter'],
            'E1' => ['Others', 'Hydraulic tank'], 'E2' => ['Others', 'Fuel tank'], 'G1' => ['Others', 'Air filter'],
        ],
        'awp' => [
            'B1' => ['Machine overall view', 'Side view 1'], 'B2' => ['Machine overall view', 'Side view 2'],
            'C1' => ['Control panel', 'Ground controls'], 'C2' => ['Control panel', 'Platform controls'],
            'A1' => ['Others', 'Casters and wheels'], 'A2' => ['Others', 'Outriggers and footpads'],
            'E2' => ['Others', 'Columns, chains and cables'], 'E1' => ['Others', 'Hydraulic power unit / tank'],
            'D1' => ['Others', 'Battery'], 'G1' => ['Others', 'Serial plate'], 'F1' => ['Others', 'Tilt-back frame'],
        ],
    ];

    private const PRE_OP = [
        'boom_lift' => [
            ['Engine : Oil leak, oil level, radiator fluid level, drive motors, fuel, fasteners, exhaust, air filter, etc'],
            ['In-line Fuel Filter & Fuel strainer are clean?', 'Fuel System', 'In-line fuel filter & fuel strainer are clean?'],
            ['Battery : Fluid leak, acid level, cables and connections, battery voltage & amps, etc', null, null, 'battery'],
            ['Hydraulics : Oil leak, oil level, hoses, fittings, cylinders, manifolds, tank, etc'],
            ['Electrical : Components, wiring, electrical cables, etc'],
            ['Brakes & Boom : Brake release components & wear pads condition'],
            ['Tires & wheels : Rim damage, sidewall, tread'],
            ['Limit switches, alarm, horn, beacon (if equipped) : Component damage, improper installation'],
            ['Nuts, bolts, fasteners : Component damage, improper installation'],
            ['Steering Axle thrust washer and pin bush', 'Steering Axle', 'Steering axle thrust washer and pin bush in good condition (no excessive wear)'],
            ['Drive & turntable motors, drive hubs : Component damage, improper installation'],
            ['Fuel Level : More than half tank'],
            [self::TIRE_KEY, null, null, 'tire'],
        ],
        'scissor_lift' => [
            ['Engine : oil leak, oil level, radiator fluid level, drive motors, fuel, fasteners, exhaust, air filter, etc'],
            ['In-line Fuel Filter & Fuel strainer are clean?', 'Fuel System', 'In-line fuel filter & fuel strainer are clean?'],
            ['Battery ; fluid leak, acid level, cables and connections, battery voltage & amps, etc', 'Battery', 'Fluid leak, acid level, cables and connections, battery voltage & amps, etc', 'battery'],
            ['Hydraulics : Oil leak, oil level, hoses, fittings, cylinders, manifolds, tank, etc'],
            ['Electrical : Components, wiring, electrical cables, etc'],
            ['Brakes /Scissor Arm : Brake release components & wear pads condition', 'Brakes / Scissor Arm'],
            ['Tires & wheels : Rim damage, sidewall, tread'],
            ['Limit switches, alarm, horn, beacon (if equipped) : Component damage, improper installation'],
            ['Nuts, bolts, fasteners : Component damage, improper installation'],
            ['Fuel Level : More than half tank'],
            [self::TIRE_KEY, null, null, 'tire'],
        ],
        // Genie AWP Super Series operator's manual, Pre-operation Inspection (zul, 19 Dec).
        'awp' => [
            ["Operator's manual : Complete, legible and in the storage container in the platform"],
            ['Decals : All decals legible and in place'],
            ['Battery : Fluid leaks and proper fluid level (add distilled water if needed)', null, null, 'battery'],
            ['Auxiliary batteries : 8 x 1.5V AA batteries; battery is not weak'],
            ['Hydraulic oil : AC & DC models: oil leaks and proper oil level'],
            ['Electrical : Electrical components, wiring and electrical cables'],
            ['Hydraulic power unit : AC & DC models: power unit, reservoir, hoses, fittings and cylinder'],
            ['Platform entry : Damage, improperly installed or missing parts, unauthorized modifications'],
            ['Sequencing cables and pulleys : Damage, improperly installed or missing parts, unauthorized modifications'],
            ['Lifting chains and idler wheels : Damage, improperly installed or missing parts, unauthorized modifications'],
            ['Nuts, bolts and other fasteners : Damage, improperly installed or missing parts, unauthorized modifications'],
            ['Mast columns : Damage, improperly installed or missing parts, unauthorized modifications'],
            ['Breather cap : Damage, improperly installed or missing parts, unauthorized modifications'],
            ['Outriggers and footpads : Damage, improperly installed or missing parts, unauthorized modifications'],
            ['Lanyard anchorage points : Damage, improperly installed or missing parts, unauthorized modifications'],
            ['Casters and brakes (if equipped) : Damage, improperly installed or missing parts, unauthorized modifications'],
            ['Welds and structure : Cracks in welds or structural components'],
            ['Battery terminals : Inspect and clean battery terminals and all battery cable connections'],
        ],
    ];

    private const FUNCTION = [
        'boom_lift' => [
            'Ground Control' => ['Test Emergency Stop', 'Test Machine Function & Descent Alarm', 'Test Tilt Sensor', 'Test Emergency Controls', 'Test Auxiliary Controls'],
            'Platform Control' => ['Test Emergency Stop', 'Test Horn', 'Test Foot Switch', 'Test Machine Function & Descent Alarm', 'Test Steering',
                'Test Drive and Braking', 'Test Drive Enable System', 'Test Limited Drive Speed', 'Test Oscillating Axle (if equipped)',
                'Test Emergency Controls', 'Test Auxiliary Controls', 'Test Aircraft Protection Package (if equipped)'],
        ],
        'scissor_lift' => [
            'Ground Control' => ['Test Emergency Stop', 'Up/Down function', 'Auxiliary lowering function'],
            'Platform Control' => ['Test Horn', 'Up/Down & Enable function', 'Test Steering', 'Test Drive & Braking', 'Test Limited Drive Speed',
                'Test Up Limit Switch / Outriggers', 'Test Tilt Sensor Operation', 'Test Auxiliary Lowering'],
        ],
        // Genie AWP Super Series operator's manual, Function Tests.
        'awp' => [
            'Ground Control' => ['Outrigger interlock display lights on for each outrigger', 'Test Emergency Stop (up/down should not operate)',
                'Test Auxiliary Platform Lowering - AC & DC models', 'Test Manual Lowering (valve at the bottom of the hydraulic cylinder)'],
            'Platform Control' => ['Test Emergency Stop (up/down should not operate)', 'Test Up/Down function',
                'Test Outrigger Interlock (up/down should not operate with a leveling jack released)', 'Test Auxiliary Platform Lowering - AC & DC models'],
        ],
    ];

    /** [item, level] */
    private const MAINTENANCE = [
        'boom_lift' => [
            ['Check High Pressure Hydraulic Filter Condition Indicator', 1], ['Inspect/Replace Fuel Filter/Water Separator (every 100 hrs)', 1],
            ['Check/Adjust Engine RPM', 1], ['Grease Turntable Rotation Bearing and Rotate Gear (every 100 hrs)', 1],
            ['Check/Add/Replace Drive Hub Oil and Fastener / Mounting Bolt Torque', 1], ['Inspect Battery', 1],
            ['Inspect Electrical Wiring / Electrical Contactors', 1], ['Test Key Switch', 1], ['Check Exhaust System', 1], ['Check Engine Belts', 1],
            ['Check Oil Cooler and Cooling Fins', 1], ['Inspect Tires, Wheels and Lug Nut Torque', 1], ['Confirm Proper Brake Configuration', 1],
            ['Test Ground Control Override', 1], ['Check Oscillate Directional Valve Linkage (if equipped)', 1], ['Test Platform Self-Levelling', 1],
            ['Test Engine Idle Select Operation', 1], ['Test Fuel Select Operation - Gasoline/LPG Models', 1], ['Test Drive Brakes', 1],
            ['Test Drive Speed - Stowed Position', 1], ['Test Drive Speed - Raised or Extended Position', 1], ['Test Alarm Package (if equipped)', 1],
            ['Test Turntable Rotation Stop', 1], ['Test or Replace Hydraulic Oil', 1], ['Inspect Fuel and Hydraulic Tank Cap Venting Systems', 1],
            ['Test Emergency Power System', 1], ['Inspect Hydraulic Tank Cap Venting System', 1],
            ['Grease Platform Overload Mechanism (if equipped)', 3], ['Test Platform Overload System (if equipped)', 3],
            ['Check Boom Wear Pads', 4], ['Check Turntable Rotation Bearing Bolts', 4], ['Inspect Turntable Bearing Wear', 4],
            ['Check Free-wheel Configuration', 4], ['Replace Hydraulic Tank Return Filter Element', 4], ['Perform Engine Maintenance', 4],
            ['Grease Steer Axle Wheel Bearings, 2WD Models', 4],
        ],
        'scissor_lift' => [
            ['Check/Replace Medium & High Pressure Hydraulic Filter Elements', 4], ['Inspect Batteries', 1], ['Inspect Electrical Wiring', 1],
            ['Drain the fuel filter/water separator', 1], ['Check/Replace Drive Hub Oil', 4], ['Check & adjust fan belt', 2],
            ['Check/Replace fuel filter', 3], ['Check/Replace Engine Air Filter Element', 2], ['Check & adjust engine RPM (if required)', 2],
            ['Check pressure in each air-filled tire', 2], ['Check oil level / top-up drive hub oil (if required) and Fastener Torque', 2],
            ['Check/Test Hydraulic Oil', 2], ['Inspect Fuel and Hydraulic Tank Cap Venting System', 2],
            ['Inspect Hydraulic Tank Cap Venting System', 2],
            ['Test Platform Overload System (if equipped)', 3], ['Check / Test Down Limit Switch function/height', 3],
            ['Check/Replace the Hydraulic Tank Breather Cap', 3], ['Check the Scissor Arm Wear Pads', 4], ['Check Free-wheel Configuration', 4],
            ['Test/Replace Hydraulic Oil', 4],
        ],
        // Genie IWP Maintenance Inspection Report: [item, level, code].
        'awp' => [
            ['Damage, loose or missing parts', 1, 'A-4'], ['Hydraulic leaks', 1, 'A-5'], ['Check hydraulic oil level', 1, 'A-6'],
            ['Test base operation - IWP only', 1, 'A-7'], ['Auxiliary lowering', 1, 'A-8'], ['Manual lowering', 1, 'A-9'], ['Columns', 1, 'A-10'],
            ['Sequencing cables', 1, 'A-11'], ['Interlock system', 1, 'A-12'], ['Power and function controls', 1, 'A-13'],
            ['Lifting chains and idler wheels', 1, 'A-14'], ['Breather cap', 1, 'A-15'],
            ['Batteries', 2, 'B-1'], ['Electrical wiring', 2, 'B-2'], ['Welds', 2, 'B-3'], ['Tilt-back operation', 2, 'B-4'],
            ['Lifting chain adjustment', 2, 'B-5'], ['Clean and lubricate columns', 2, 'B-6'], ['Lifting capacity', 2, 'B-7'],
            ['Sequencing cables', 2, 'B-8'], ['Proper outrigger length', 2, 'B-9'], ['Outrigger footpads', 2, 'B-10'],
            ['Level sensing - IWP models', 2, 'B-11'], ['Chain adjustment - IWP-20S with outreach', 2, 'B-12'],
            ['Caster and wheels', 4, 'C-1'], ['Mast assembly', 4, 'C-2'], ['Lifting chains', 4, 'C-3'], ['Hydraulic oil', 4, 'C-4'],
            ['Auxiliary platform lowering batteries', 4, 'C-5'],
        ],
    ];

    public static function supports(?string $type): bool
    {
        return isset(self::PRE_OP[$type]);
    }

    /** 0 = no maintenance section (receiving; AWP receiving = daily), else 1..4 (see class note). */
    public static function level(string $kind, ?string $interval, ?string $type = null): int
    {
        if ($kind === 'receiving') {
            return $type === 'awp' ? 1 : 0;
        }
        $t = strtolower((string) $interval);

        return match (true) {
            $kind === 'pdi' => 1,
            str_contains($t, '1000') || str_starts_with($t, 'annually') => 4,
            str_contains($t, '500') || str_contains($t, 'semi') => 3,
            str_contains($t, '250') || str_contains($t, '750') || str_contains($t, 'quarterly') => 2,
            default => 1,
        };
    }

    /** Items added for one power option only (update-46); reports without an option leave them out. */
    private const ADDED = ['Inspect Hydraulic Tank Cap Venting System'];

    /** Does an item (by its text) or photo slot (by code) apply to this power option? null = report without one. */
    public static function applies(string $type, string $key, ?string $power): bool
    {
        $only = self::ONLY[$type][$key] ?? null;
        if ($only === null) {
            return true;
        }

        return $power === null || $power === '' ? ! in_array($key, self::ADDED, true) : in_array($power, $only, true);
    }

    /** A power option that is valid for the type, else null. */
    public static function power(?string $type, ?string $power): ?string
    {
        return in_array($power, self::POWER[$type] ?? [], true) ? $power : null;
    }

    /** The power option set on the machine in Fleet (machines.boom_type; IC until update-137), if it fits the type. */
    public static function setPower(?string $type, ?string $boomType): ?string
    {
        $b = strtoupper(trim((string) $boomType));

        return self::power($type, $b === 'IC' ? 'RT' : $b);
    }

    /** An own machine's power option: the one set in Fleet, else a best guess from its model. null = not known, the inspector picks it. */
    public static function guessPower(?string $type, ?string $model, ?string $boomType = null): ?string
    {
        $m = strtoupper((string) $model);
        if ($set = self::setPower($type, $boomType)) {
            return $set;
        }

        return match ($type) {
            'boom_lift' => match (true) {
                $m === '' => null,
                (bool) preg_match('/\bDC\b|E-?DRIVE|\bE\d{3}|\d+EJ\b|\/\d+N\b/', $m) => 'DC', // Z-45/25J DC, E450AJ, AB16EJ, Z-30/20N
                default => 'RT',
            },
            'scissor_lift' => match (true) {
                $m === '' => null,
                (bool) preg_match('/RT\b|\b(GS-?)?(26|32|33|40|43|53|54)(68|69|84|90|94)\b|GS-5390/', $m) => 'RT',
                default => 'DC',
            },
            'awp' => $m === '' ? null : (str_contains($m, 'AC') ? 'AC' : 'DC'),
            default => null,
        };
    }

    /**
     * Sections with their items for a machine type and power option. Each item: key, label, detail, group, type
     * (check|tire|battery), level (maintenance), legacy (Glide key for past answers), idx (position in the full list,
     * used in the form's field names), no (number as printed).
     *
     * @return array<string, list<array>>
     */
    public static function sections(string $type, ?string $power = null): array
    {
        if (! self::supports($type)) {
            return [];
        }
        $power = self::power($type, $power);
        $pre = array_map(function ($row) {
            [$key, $label, $detail, $kind] = $row + [null, null, null, 'check'];
            $parts = preg_split('/\s*[:;]\s+/', $key, 2);

            return ['key' => $key, 'label' => $label ?? $parts[0], 'detail' => $detail ?? ($parts[1] ?? null), 'group' => null,
                'type' => $kind, 'level' => 0, 'legacy' => null];
        }, self::PRE_OP[$type]);
        $fn = [];
        foreach (self::FUNCTION[$type] as $group => $items) {
            foreach ($items as $label) {
                $fn[] = ['key' => $group.': '.$label, 'label' => $label, 'detail' => null, 'group' => $group, 'type' => 'check', 'level' => 0,
                    'legacy' => $label === 'Test Auxiliary Controls' && $group === 'Platform Control' ? 'Test Auxilliary Controls' : $label];
            }
        }
        $mt = array_map(fn ($r) => ['key' => isset($r[2]) ? $r[2].' '.$r[0] : $r[0], 'label' => $r[0], 'detail' => null, 'group' => null,
            'type' => 'check', 'level' => $r[1], 'legacy' => null, 'code' => $r[2] ?? null], self::MAINTENANCE[$type]);

        $out = [];
        foreach (['pre_operational' => $pre, 'function_test' => $fn, 'service_maintenance' => $mt] as $s => $items) {
            foreach ($items as $i => $it) {
                $it['idx'] = $i;
                if (self::applies($type, $it['key'], $power)) {
                    $out[$s][] = $it;
                }
            }
        }
        // Numbering as printed: boom 1.1, 2.1 (per control panel), 3.1; scissor runs 1..32 with one number per control panel.
        $n = 0;
        $sec = 0;
        foreach ($out as $s => $items) {
            $sec++;
            $i = 0;
            $group = null;
            foreach ($items as $k => $it) {
                if ($it['group'] === null || $it['group'] !== $group || $s === 'service_maintenance') {
                    $i++;
                    $n++;
                    $group = $it['group'];
                }
                $out[$s][$k]['no'] = $type === 'scissor_lift' ? (string) $n : $sec.'.'.$i;
            }
        }

        return $out;
    }

    /** Sections shown in a report of this kind, level and power option (RI: no maintenance; maintenance cut to the level). */
    public static function forReport(string $type, string $kind, ?string $interval, ?string $power = null): array
    {
        $level = self::level($kind, $interval, $type);
        $all = self::sections($type, $power);
        if ($level === 0) {
            unset($all['service_maintenance']);
        } elseif (isset($all['service_maintenance'])) {
            $all['service_maintenance'] = array_values(array_filter($all['service_maintenance'], fn ($i) => $i['level'] <= $level));
        }

        return $all;
    }

    /** The saved answer of one item (past reports: also under its Glide name), or null. */
    public static function answer(array $answers, string $section, array $item): ?array
    {
        return $answers[$section][$item['key']] ?? ($item['legacy'] ? ($answers[$section][$item['legacy']] ?? null) : null);
    }

    /** Parts that can be ticked as replaced (engine parts only on RT machines; any on a report without an option). */
    public static function parts(?string $type, ?string $power): array
    {
        $engine = $type === 'awp' || self::power($type, $power) === 'DC';
        $parts = array_values(array_filter(self::PARTS, fn ($p) => ! $engine || ! in_array($p, self::ENGINE_PARTS, true)));
        if ($type === 'awp' && $power === 'AC') {
            $parts = array_values(array_diff($parts, ['Battery']));
        }

        return $parts;
    }

    /** Photo slots of a machine type grouped: group => [code => label]. */
    public static function photoGroups(string $type, ?string $power = null): array
    {
        $g = [];
        foreach (self::PHOTOS[$type] ?? [] as $code => [$group, $label]) {
            if (! self::applies($type, $code, self::power($type, $power))) {
                continue;
            }
            $g[$group][$code] = $label;
        }

        return $g;
    }
}
