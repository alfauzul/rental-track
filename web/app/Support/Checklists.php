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
 * AWP (push-around mast lifts, Genie IWP manual, zul 19 Dec): maintenance = the manual's Checklist A (daily, level 1),
 * B (quarterly / 250 h, level 2) and C (annual / 1000 h, level 4); PDI and RI both follow the daily inspection (A).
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
    public const MAX_BATTERIES = ['boom_lift' => 24, 'scissor_lift' => 8, 'awp' => 4];

    /** Report no. prefix and PDF title per machine type. */
    public const PREFIX = ['boom_lift' => 'PM-B-', 'scissor_lift' => 'PM-S-', 'awp' => 'PM-A-'];

    public const TITLES = ['boom_lift' => 'BOOM LIFTS INSPECTION REPORT', 'scissor_lift' => 'SCISSOR LIFTS INSPECTION REPORT',
        'awp' => 'AWP (MAST LIFT) INSPECTION REPORT'];

    public const TIRE_KEY = 'Tire Type : Foam/Air/Solid';

    public const CCA_KEY = 'Battery CCA';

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
            'D1' => ['Others', 'Battery'], 'D2' => ['Others', 'Hour meter'], 'G1' => ['Others', 'Serial plate'],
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
        'awp' => [
            ['Manuals & decals : Operator\'s, safety and responsibilities manuals in the storage container; decals legible and in place'],
            ['Battery : Fluid level, terminals, cables and connections, charger, battery voltage', null, null, 'battery'],
            ['Hydraulics : Oil leak, oil level, hoses, fittings, power unit, tank'],
            ['Electrical : Components, wiring, electrical cables, control box'],
            ['Columns : Damage, dents, cracks, column alignment and wear pads'],
            ['Lifting chains, sequencing cables & idler wheels : Wear, damage, tension, improper installation'],
            ['Outriggers & footpads : Damage, pins, sockets, footpads, outrigger interlock switches'],
            ['Casters & wheels : Damage, wheel bolts, caster locks'],
            ['Platform & gate : Guardrails, entry gate / bar, floor, lanyard anchorage'],
            ['Base & tilt-back : Base damage, tilt-back handle, transport wheels'],
            ['Nuts, bolts, fasteners : Component damage, improper installation'],
            ['Breather cap : Clean, not blocked, in place'],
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
        'awp' => [
            'Ground Control' => ['Test Emergency Stop', 'Test Up/Down function', 'Test Outrigger Interlock System (no lifting unless all outriggers are set)',
                'Test Auxiliary Lowering', 'Test Manual Lowering'],
            'Platform Control' => ['Test Emergency Stop', 'Test Up/Down function', 'Test Level Sensing / Tilt Alarm (IWP models)',
                'Test Base Operation (IWP only)', 'Test Auxiliary Platform Lowering'],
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
            ['Test Emergency Power System', 1],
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
            ['Test Platform Overload System (if equipped)', 3], ['Check / Test Down Limit Switch function/height', 3],
            ['Check/Replace the Hydraulic Tank Breather Cap', 3], ['Check the Scissor Arm Wear Pads', 4], ['Check Free-wheel Configuration', 4],
            ['Test/Replace Hydraulic Oil', 4],
        ],
        // Genie IWP Maintenance Inspection Report: [item, level, code].
        'awp' => [
            ['Inspect the manuals and decals', 1, 'A-1'], ['Pre-operation inspection', 1, 'A-2'], ['Function tests', 1, 'A-3'],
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

    private const AWP_GROUPS = ['A' => 'Checklist A (daily / every 8 hours)', 'B' => 'Checklist B (quarterly / every 250 hours)',
        'C' => 'Checklist C (annually / every 1000 hours)'];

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

    /**
     * Sections with their items for a machine type. Each item: key, label, detail, group, type (check|tire|battery),
     * level (maintenance), legacy (Glide key for past answers), no (number as printed).
     *
     * @return array<string, list<array>>
     */
    public static function sections(string $type): array
    {
        if (! self::supports($type)) {
            return [];
        }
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
        $mt = array_map(fn ($r) => ['key' => isset($r[2]) ? $r[2].' '.$r[0] : $r[0], 'label' => $r[0], 'detail' => null, 'group' => isset($r[2]) ? self::AWP_GROUPS[$r[2][0]] : null,
            'type' => 'check', 'level' => $r[1], 'legacy' => null, 'code' => $r[2] ?? null], self::MAINTENANCE[$type]);

        $out = ['pre_operational' => $pre, 'function_test' => $fn, 'service_maintenance' => $mt];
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
                $out[$s][$k]['no'] = $it['code'] ?? ($type === 'scissor_lift' ? (string) $n : $sec.'.'.$i);
            }
        }

        return $out;
    }

    /** Sections shown in a report of this kind and level (RI: no maintenance; maintenance cut to the level). */
    public static function forReport(string $type, string $kind, ?string $interval): array
    {
        $level = self::level($kind, $interval, $type);
        $all = self::sections($type);
        if ($level === 0) {
            unset($all['service_maintenance']);
        } elseif (isset($all['service_maintenance'])) {
            $all['service_maintenance'] = array_values(array_filter($all['service_maintenance'], fn ($i) => $i['level'] <= $level));
        }

        return $all;
    }

    /** Photo slots of a machine type grouped: group => [code => label]. */
    public static function photoGroups(string $type): array
    {
        $g = [];
        foreach (self::PHOTOS[$type] ?? [] as $code => [$group, $label]) {
            $g[$group][$code] = $label;
        }

        return $g;
    }
}
