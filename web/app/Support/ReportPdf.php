<?php

namespace App\Support;

use App\Models\InspectionReport;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Service report PDF, one layout per machine type like the Service App's BL-/SL-Template. */
class ReportPdf
{
    public static function render(InspectionReport $report): string
    {
        $report->loadMissing('machine', 'photos');
        $type = $report->machine_type;
        $power = $report->power();
        $sections = Checklists::sections($type, $power);
        $level = Checklists::level($report->kind, $report->inspection_type, $type);
        $answers = $report->answers();

        // Result per item as printed: ✓ / ✕ / NA, a value (tire type), "-" when not part of this inspection.
        $results = [];
        foreach ($sections as $section => $items) {
            foreach ($items as $it) {
                $a = $answers[$section][$it['key']] ?? ($it['legacy'] ? ($answers[$section][$it['legacy']] ?? null) : null);
                $out = match ($a['result'] ?? null) { 'pass' => '✓', 'fail' => '✕', 'na' => 'NA', default => $a['value'] ?? '' };
                if ($section === 'service_maintenance' && $it['level'] > $level) {
                    $out = '-';
                }
                $results[$section][$it['key']] = $out;
            }
        }

        $photos = [];
        foreach ($report->photos as $p) {
            $src = self::image($p->drive_file_id ? fn () => GoogleDrive::content($p->drive_file_id) : ($p->source_url ? fn () => Http::timeout(30)->get($p->source_url)->throw()->body() : null), 900);
            if ($src) {
                $photos[$p->slot === 'additional' ? 'additional' : $p->slot][] = ['src' => $src, 'title' => $p->title, 'description' => $p->description];
            }
        }

        $sig = fn ($v) => ! $v ? null : (str_starts_with($v, 'data:image/') ? $v : self::image(
            fn () => ($id = GoogleDrive::idFrom($v)) ? GoogleDrive::content($id) : Http::timeout(30)->get($v)->throw()->body(), 400));
        $asset = fn ($f) => 'data:image/png;base64,'.base64_encode((string) file_get_contents(resource_path('pdf/'.$f)));

        $html = view('pdf.report', [
            'r' => $report, 'm' => $report->machine, 'type' => $type, 'sections' => $sections, 'results' => $results,
            'batteries' => $report->batteries(), 'cca' => $answers['pre_operational'][Checklists::CCA_KEY]['value'] ?? null,
            'parts' => $report->parts(), 'photos' => $photos, 'slots' => Checklists::photoGroups($type, $power), 'power' => $power,
            'sigInspected' => $sig($report->inspected_signature_url), 'sigChecked' => $sig($report->checked_signature_url),
            'logo' => $asset('logo.png'),
            'drawing' => $asset(['boom_lift' => 'boom-sides.png', 'scissor_lift' => 'scissor-sides.png', 'awp' => 'awp.png'][$type]),
            'drawing2' => $type === 'boom_lift' ? $asset('boom-front.png') : null,
        ])->render();

        $fonts = storage_path('app/dompdf-fonts');
        if (! is_dir($fonts)) {
            @mkdir($fonts, 0775, true);
        }
        $options = new Options([
            'defaultFont' => 'DejaVu Sans', 'isRemoteEnabled' => false, 'isHtml5ParserEnabled' => true,
            'fontDir' => $fonts, 'fontCache' => $fonts, 'tempDir' => sys_get_temp_dir(), 'chroot' => [resource_path('pdf')],
            'dpi' => 96,
        ]);
        $pdf = new Dompdf($options);
        $pdf->setPaper('A4', 'portrait');
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->render();
        $canvas = $pdf->getCanvas();
        $canvas->page_text($canvas->get_width() - 60, $canvas->get_height() - 24, '{PAGE_NUM} / {PAGE_COUNT}', null, 7, [0.4, 0.4, 0.4]);

        return $pdf->output();
    }

    /** A photo as a small JPEG data URL (smaller PDF, less memory); null when it can't be fetched. */
    private static function image(?callable $fetch, int $max): ?string
    {
        if (! $fetch) {
            return null;
        }
        try {
            $bytes = $fetch();
        } catch (Throwable $e) {
            report($e);

            return null;
        }
        if (! function_exists('imagecreatefromstring') || ! ($im = @imagecreatefromstring($bytes))) {
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: 'image/jpeg';

            return str_starts_with($mime, 'image/') ? 'data:'.$mime.';base64,'.base64_encode($bytes) : null;
        }
        $w = imagesx($im);
        $h = imagesy($im);
        $k = min(1, $max / max($w, $h));
        $out = imagecreatetruecolor(max(1, (int) round($w * $k)), max(1, (int) round($h * $k)));
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        imagecopyresampled($out, $im, 0, 0, 0, 0, imagesx($out), imagesy($out), $w, $h);
        ob_start();
        imagejpeg($out, null, 75);
        $jpg = ob_get_clean();
        imagedestroy($im);
        imagedestroy($out);

        return 'data:image/jpeg;base64,'.base64_encode($jpg);
    }
}
