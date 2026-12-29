<?php

namespace App\Support;

use App\Http\Controllers\ServiceController;
use App\Models\InspectionReport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A PDI done soon after the RI can take over the RI's checklist (zul 29 Dec, update-143). The button on the PDI form fills
 * in the form only: the inspector does the rest (maintenance items) and nothing is saved until they save the PDI.
 *
 * - The machine's latest completed RI, dated on or before the PDI's day, at most ReadyRules::riCopyDays() days earlier.
 * - Not when the machine was mobbed or demobbed after that RI: it then needs a new look.
 * - Items that failed on the RI (and general checks answered No) are not copied, so they are checked again.
 * - Copied: general checks, checklist answers, tire type, battery readings. Not: hourmeter, photos, findings, signatures.
 */
class RiCopy
{
    /** @return array{ri: ?InspectionReport, why: ?string} why = the reason an RI that exists can't be copied */
    public static function find(int $machineId, CarbonImmutable $at): array
    {
        $none = ['ri' => null, 'why' => null];
        $ri = InspectionReport::live()->completed()->where('kind', 'receiving')->where('machine_id', $machineId)
            ->where('report_date', '<=', $at->endOfDay())->orderByDesc('report_date')->orderByDesc('id')->first();
        if (! $ri || ! Checklists::supports($ri->machine_type)) {
            return $none;
        }
        $name = $ri->report_no.' ('.$ri->report_date->format('j M Y').')';
        $moved = fn (string $kind, $after) => DB::table('movements')->where('machine_id', $machineId)->whereNull('deleted_at')->where('kind', $kind)
            ->where('status', 'done')->where('done_at', '>', $after)->where('done_at', '<=', $at)->exists();
        // An RI counts for a DEMOB of the same day, whatever the time (as in Readiness).
        if ($moved('mob', $ri->report_date) || $moved('demob', $ri->report_date->copy()->endOfDay())) {
            return ['why' => "The checklist of RI $name can't be copied, because the machine has moved since."] + $none;
        }
        $days = ReadyRules::riCopyDays();
        if ($ri->report_date->copy()->startOfDay()->diffInDays($at->startOfDay()) > $days) {
            return ['why' => "The checklist of RI $name can't be copied: ".($days ? 'it is more than '.ReadyRules::count($days, 'day').' before this PDI.' : 'only an RI of the same day can be copied.')] + $none;
        }

        return ['ri' => $ri, 'why' => null];
    }

    /** What the PDI form fills in, by the form's own field names. */
    public static function fields(InspectionReport $ri): array
    {
        $answers = $ri->answers();
        $ans = $checks = $again = [];
        $battery = true;
        foreach ($ri->sectionsFor($answers) as $section => $items) {
            foreach ($items as $it) {
                $result = Checklists::answer($answers, $section, $it)['result'] ?? null;
                if ($result === 'fail') {
                    $again[] = ($it['group'] ? $it['group'].': ' : '').$it['label'];
                    $battery = $battery && $it['type'] !== 'battery';
                } elseif ($result) {
                    $ans["ans[$section-{$it['idx']}]"] = $result;
                }
            }
        }
        foreach (ServiceController::GENERAL_CHECKS as $i => $check) {
            $a = ((array) $ri->general_checks)[$check] ?? null;
            if ($a === 'No') {
                $again[] = $check;
            } elseif ($a) {
                $checks["checks[$i]"] = $a;
            }
        }
        $tire = $answers['pre_operational'][Checklists::TIRE_KEY]['value'] ?? null;
        $volts = $battery ? $ri->batteries() : collect();

        return [
            'type' => $ri->machine_type,
            'label' => $ri->report_no.' ('.$ri->report_date->format('j M Y').($ri->inspected_by_name ? ', by '.$ri->inspected_by_name : '').')',
            'remark' => 'Checklist copied from RI '.$ri->report_no.' ('.$ri->report_date->format('j M Y').').',
            'radios' => $checks + $ans + (in_array($tire, Checklists::TIRE_TYPES, true) ? ['tire_type' => $tire] : []),
            'total' => $volts['Battery Total Voltage'] ?? null,
            'cca' => $battery ? ($answers['pre_operational'][Checklists::CCA_KEY]['value'] ?? null) : null,
            'cells' => $volts->filter(fn ($v, $k) => preg_match('/^Battery \d+$/', $k))->map(fn ($v) => (float) $v)->values()->all(),
            'again' => $again,
        ];
    }
}
