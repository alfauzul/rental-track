<?php

namespace App\Support;

use App\Models\InspectionReport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * A completed PM also counts as the machine's PDI (zul 29 Dec, update-141). The PM checklist holds every item of the PDI
 * checklist, so a completed PDI report is made from it, linked by inspection_reports.combined_pm_id.
 *
 * - Own fleet only, and not for a PM done while the machine is out on site: a PDI comes before a MOB, so the machine needs
 *   its own after it is back.
 * - Dated as the PM. A machine still waiting for its RI needs that first; a PDI older than the RI is asked again (Readiness).
 * - The PDI follows its PM: reopened, completed again and deleted together, never edited by itself.
 * - Photos are not copied: InspectionReport::photos() of the PDI reads the PM's.
 * - Left on the PM: parts replaced, category and the customer's sign-off (the customer signed for the PM). No second timesheet entry.
 */
class PmPdi
{
    private const COPIED = ['machine_id', 'machine_type', 'job_id', 'report_date', 'completed_at', 'hourmeter', 'customer', 'site_location', 'boom_type',
        'power_type', 'general_checks', 'damage_notes', 'inspected_by_email', 'inspected_by_name', 'helpers', 'inspected_signature_url'];

    /**
     * After a PM is completed: makes its PDI, or brings the one it has up to date.
     *
     * @param  bool  $new  completed for the first time in the app: a PM from before update-141 gets no PDI when it is corrected
     * @return array{pdi: ?InspectionReport, note: string} note = what to tell the person ("" when there is nothing to say)
     */
    public static function completed(InspectionReport $pm, bool $new): array
    {
        if ($pm->kind !== 'pm' || $pm->client_machine || $pm->machine?->ownership !== 'own_fleet') {
            return ['pdi' => null, 'note' => ''];
        }
        try {
            $has = $pm->combinedPdi()->exists();
            if (! $has && ! $new) {
                return ['pdi' => null, 'note' => ''];
            }
            if (! $has && Readiness::onSite($pm->machine_id, $pm->report_date)) {
                return ['pdi' => null, 'note' => 'No PDI was made with it, because the machine is out on site. It needs its PDI after it is back.'];
            }
            $pdi = DB::transaction(fn () => self::write($pm));
            $ri = Readiness::of($pm->machine_id)?->stage === 'ri';

            return ['pdi' => $pdi, 'note' => $ri ? 'The machine still needs its receiving inspection (RI).' : ''];
        } catch (Throwable $e) {
            // The PM is already completed: a problem here must not lose it.
            report($e);

            return ['pdi' => null, 'note' => 'The PDI could not be made from it, so please do the PDI separately.'];
        }
    }

    /** The PM is a draft again: its PDI does not count until the PM is completed again. */
    public static function reopened(InspectionReport $pm): void
    {
        $pm->combinedPdi()->update(['status' => 'draft', 'updated_at' => now()]);
    }

    /** The PM draft is deleted: its PDI goes with it. */
    public static function deleted(InspectionReport $pm): void
    {
        $pm->combinedPdi()->update(['deleted_at' => now()]);
    }

    private static function write(InspectionReport $pm): InspectionReport
    {
        // One at a time per PM, so Complete pressed twice cannot make two.
        InspectionReport::whereKey($pm->id)->lockForUpdate()->first();
        $pdi = $pm->combinedPdi()->first() ?? new InspectionReport(['combined_pm_id' => $pm->id, 'report_no' => InspectionReport::nextNumber($pm->machine_type)]);
        $no = $pdi->report_no;
        $pdi->fill($pm->only(self::COPIED) + [
            'kind' => 'pdi', 'status' => 'completed', 'inspection_type' => 'Daily / Every 8 Hours', 'updated_at' => now(),
            'remarks' => rtrim('This PDI was combined with PM '.$pm->report_no.' ('.$pm->workName().').'."\n".$pm->remarks),
            // The PDF is made when it is first opened, or by the daily task that sends it to Drive: its photos are fetched
            // from Drive again, which would double the wait on Complete.
            'pdf_file' => 'reports/'.$no.'.pdf',
        ])->save();
        Storage::disk('local')->delete($pdi->pdf_file);
        $pdi->update(['pdf_url' => route('service.reports.pdf', $pdi)]);

        DB::table('checklist_answers')->where('report_id', $pdi->id)->delete();
        $answers = $pm->answers();
        $rows = [];
        foreach ($pdi->sections() as $section => $items) {
            foreach (array_column($items, 'key') as $key) {
                if ($a = $answers[$section][$key] ?? null) {
                    $rows[] = ['report_id' => $pdi->id, 'section' => $section, 'item' => $key] + $a;
                }
            }
        }
        if ($cca = $answers['pre_operational'][Checklists::CCA_KEY] ?? null) {
            $rows[] = ['report_id' => $pdi->id, 'section' => 'pre_operational', 'item' => Checklists::CCA_KEY] + $cca;
        }
        DB::table('checklist_answers')->insert($rows);

        DB::table('battery_readings')->where('report_id', $pdi->id)->delete();
        DB::table('battery_readings')->insert($pm->batteries()->map(fn ($v, $label) => ['report_id' => $pdi->id, 'label' => $label, 'voltage' => $v])->values()->all());

        return $pdi;
    }
}
