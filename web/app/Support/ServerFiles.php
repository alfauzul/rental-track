<?php

namespace App\Support;

use App\Hr\HrFiles;
use App\Models\InspectionReport;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Every uploaded or made file belongs on Google Drive (update-101, zul 25 Dec). A file is first saved on the server, so nobody
 * loses an upload when Google is unavailable, and moved to Drive right after. What did not get there waits here: the daily task
 * and the button in Settings > Google Drive send it later. HR files are then removed from the server; report PDFs and
 * Home cards also keep a server copy, only to open fast.
 */
class ServerFiles
{
    public const LABELS = ['leave' => 'Leave attachments', 'photo' => 'Selfies and profile photos', 'report' => 'Report PDFs', 'card' => 'Home cards', 'clock' => 'Attendance clock files'];

    /** What is not on Drive yet. @return array<string, list<int|string|array{string, string, int}>> kind => ids (photo: table, column, id) */
    public static function waiting(): array
    {
        $photos = [];
        foreach ([['hr_attendance', 'in_photo', 'id'], ['hr_attendance', 'out_photo', 'id'], ['hr_profiles', 'photo', 'staff_id']] as [$table, $column, $key]) {
            foreach (DB::table($table)->where($column, 'like', 'local:%')->orderBy($key)->pluck($key) as $id) {
                $photos[] = [$table, $column, (int) $id];
            }
        }

        return array_filter([
            'leave' => DB::table('hr_leaves')->where('attachment', 'like', 'local:%')->orderBy('id')->pluck('id')->all(),
            'photo' => $photos,
            'report' => InspectionReport::where('status', 'completed')->whereNull('deleted_at')->whereNotNull('pdf_file')
                ->where(fn ($q) => $q->whereNull('pdf_url')->orWhere('pdf_url', 'not like', 'https://drive.google.com/%'))->orderBy('id')->pluck('id')->all(),
            'card' => array_column(array_filter(HomeCards::all(), HomeCards::waits(...)), 'id'),
            'clock' => DB::table('hr_clock_uploads')->where('file', 'like', 'local:%')->orderBy('id')->pluck('id')->all(),
        ]);
    }

    /** Sends one file to Drive. Throws when that did not work; the file then stays on the server. */
    public static function send(string $kind, int|string|array $id): void
    {
        match ($kind) {
            'leave' => HrFiles::leaveToDrive((int) $id),
            'photo' => HrFiles::photoToDrive(...$id),
            'report' => self::report(InspectionReport::findOrFail($id)),
            'card' => HomeCards::toDrive((string) $id),
            'clock' => HrFiles::clockToDrive((int) $id),
        };
    }

    /** Right after an upload: sends the file when Drive is connected; a problem is only logged, the file goes later. */
    public static function trySend(string $kind, int|string|array $id): ?Throwable
    {
        if (! GoogleDrive::connected()) {
            return null;
        }
        try {
            self::send($kind, $id);
        } catch (Throwable $e) {
            report($e);

            return $e;
        }

        return null;
    }

    /**
     * Sends what is waiting, for about this many seconds. One bad file does not stop the others.
     *
     * @return array{sent: int, left: int, problems: list<string>}
     */
    public static function sendAll(int $seconds): array
    {
        $lock = Cache::lock('server-files', $seconds + 300);
        if (! $lock->get()) {
            throw new RuntimeException('The files are being moved already. Try again in a few minutes.');
        }
        @set_time_limit($seconds + 300);
        $until = microtime(true) + $seconds;
        $sent = 0;
        $problems = [];
        try {
            GoogleDrive::check();
            foreach (self::waiting() as $kind => $ids) {
                foreach ($ids as $id) {
                    if (microtime(true) > $until) {
                        break 2;
                    }
                    try {
                        self::send($kind, $id);
                        $sent++;
                    } catch (Throwable $e) {
                        report($e);
                        $problems[] = self::LABELS[$kind].': '.$e->getMessage();
                    }
                }
            }
        } finally {
            $lock->release();
        }

        return ['sent' => $sent, 'left' => array_sum(array_map('count', self::waiting())), 'problems' => array_values(array_unique($problems))];
    }

    private static function report(InspectionReport $report): void
    {
        $disk = Storage::disk('local');
        if (! $disk->exists($report->pdf_file)) {
            $disk->put($report->pdf_file, ReportPdf::render($report));
        }
        $id = GoogleDrive::uploadFile($disk->path($report->pdf_file), $report->report_no.' - '.$report->fileLabel().'.pdf', 'application/pdf', $report->driveFolder());
        $report->update(['pdf_url' => GoogleDrive::viewLink($id)]);
    }
}
