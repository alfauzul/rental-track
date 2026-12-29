<?php

namespace App\Hr;

use App\Support\GoogleDrive;
use App\Support\Settings;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Files of the HR section, on Google Drive: Rental Track / HR, leave attachments in HR / Leave attachments (update-101).
 * Saved as "gd:<Drive id>" (attachments "gd:<Drive id>:<pdf|jpg|png>"), or "local:<path in storage/app/hr>", outside the
 * website, until Drive has the file (see ServerFiles). Everything is opened through HrController, which checks who is
 * asking: leave attachments can be medical certificates, so their Drive id is never shown.
 */
class HrFiles
{
    private const MIME = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];

    /** Checks a photo taken in the browser (data:image/jpeg;base64,...) and saves it; returns its reference. */
    public static function saveJpeg(string $data, string $kind, int $maxBytes = 600000): string
    {
        $bin = str_starts_with($data, 'data:image/jpeg;base64,') ? base64_decode(substr($data, 23), true) : false;
        $info = $bin ? @getimagesizefromstring($bin) : false;
        if (! $info || $info[2] !== IMAGETYPE_JPEG || strlen($bin) > $maxBytes || $info[0] > 1200 || $info[1] > 1200) {
            Hr::fail($kind === 'attendance' ? 'A selfie is required. Please take it again.' : 'That photo could not be used. Try a different one.');
        }
        $name = $kind.'-'.now()->format('Ymd-His').'-'.Str::lower(Str::random(8)).'.jpg';
        if (GoogleDrive::connected()) {
            try {
                return 'gd:'.GoogleDrive::uploadBytes($bin, $name, 'image/jpeg', self::driveFolder());
            } catch (\Throwable $e) {
                // Clocking in must not fail because Google is unavailable: keep the photo on the server instead.
                Settings::set('drive_hr_folder', null, 'system');
                report($e);
            }
        }

        return self::saveLocal("$kind/$name", $bin);
    }

    /** Checks and saves a leave attachment on the server; leaveToDrive() then moves it to Drive. */
    public static function saveAttachment(UploadedFile $f): string
    {
        $ext = strtolower($f->getClientOriginalExtension());
        if (! $f->isValid() || $f->getSize() > 5_000_000) {
            Hr::fail('Attachment must be a file under 5 MB.');
        }
        if (! in_array($ext, ['pdf', 'jpg', 'jpeg', 'png'], true) || ! in_array($f->getMimeType(), ['application/pdf', 'image/jpeg', 'image/png'], true)) {
            Hr::fail('Attachment must be a PDF, JPG or PNG.');
        }

        return self::saveLocal('files/'.Str::lower(Str::random(32)).'.'.$ext, $f->get());
    }

    /** Keeps the Excel file of the attendance clock (already read by ClockFile) on the server; clockToDrive() then moves it to Drive. */
    public static function saveClockFile(UploadedFile $f): string
    {
        return self::saveLocal('clock/'.now()->format('Ymd-His').'-'.Str::lower(Str::random(8)).'.xlsx', $f->get());
    }

    private static function saveLocal(string $path, string $bytes): string
    {
        File::ensureDirectoryExists(dirname(storage_path("app/hr/$path")));
        File::put(storage_path("app/hr/$path"), $bytes);

        return "local:$path";
    }

    /** Moves the attachment of this leave from the server to Drive. */
    public static function leaveToDrive(int $id): void
    {
        $leave = DB::table('hr_leaves')->join('staff', 'staff.id', '=', 'hr_leaves.user_id')->where('hr_leaves.id', $id)
            ->first(['hr_leaves.attachment', 'hr_leaves.start_date', 'staff.name']);
        if (! $leave || ! str_starts_with((string) $leave->attachment, 'local:')) {
            return; // moved already
        }
        $ext = strtolower(pathinfo($leave->attachment, PATHINFO_EXTENSION));
        self::toDrive('hr_leaves', 'attachment', 'id', $id, $leave->attachment, "$leave->name $leave->start_date (leave $id).$ext",
            fn () => GoogleDrive::path(['HR', 'Leave attachments']), ":$ext");
    }

    /** Moves an uploaded attendance clock file from the server to Drive. */
    public static function clockToDrive(int $id): void
    {
        $up = DB::table('hr_clock_uploads')->find($id);
        if ($up && str_starts_with((string) $up->file, 'local:')) {
            self::toDrive('hr_clock_uploads', 'file', 'id', $id, $up->file, "Attendance clock $up->from_date to $up->to_date (upload $id).xlsx",
                fn () => GoogleDrive::path(['HR', 'Attendance clock']));
        }
    }

    /** Moves a selfie or profile photo that Drive did not take at the time. */
    public static function photoToDrive(string $table, string $column, int $id): void
    {
        $key = $table === 'hr_profiles' ? 'staff_id' : 'id';
        $ref = (string) DB::table($table)->where($key, $id)->value($column);
        if (str_starts_with($ref, 'local:')) {
            self::toDrive($table, $column, $key, $id, $ref, basename($ref), fn () => GoogleDrive::path(['HR']));
        }
    }

    /** Uploads the file and checks the copy, points the record to it, and only then removes it from the server. */
    private static function toDrive(string $table, string $column, string $key, int $id, string $ref, string $name, Closure $folder, string $suffix = ''): void
    {
        $file = storage_path('app/hr/'.substr($ref, 6));
        if (str_contains($ref, '..') || ! is_file($file)) {
            throw new RuntimeException("$name is no longer on the server.");
        }
        $drive = GoogleDrive::uploadFile($file, $name, self::MIME[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? 'application/octet-stream', $folder());
        if (DB::table($table)->where($key, $id)->where($column, $ref)->update([$column => "gd:$drive$suffix"])) {
            File::delete($file);
        } else { // replaced or moved by someone else meanwhile
            GoogleDrive::trash($drive);
        }
    }

    /** Is this Drive file private: a leave attachment (opens only through HrController::attachment) or an attendance clock file (everyone's times)? */
    public static function isAttachment(string $driveId): bool
    {
        return DB::table('hr_leaves')->where('attachment', 'like', 'gd:'.addcslashes($driveId, '%_\\').'%')->exists()
            || DB::table('hr_clock_uploads')->where('file', "gd:$driveId")->exists();
    }

    private static function driveFolder(): string
    {
        $id = Settings::get('drive_hr_folder');
        if (! $id) {
            $id = GoogleDrive::folder('HR', GoogleDrive::folder('Rental Track'));
            Settings::set('drive_hr_folder', $id, 'system');
        }

        return $id;
    }

    public static function response(?string $ref)
    {
        [$where, $path, $ext] = explode(':', $ref.'::', 4);
        abort_if($path === '' || str_contains($path, '..'), 404);
        $headers = ['Cache-Control' => 'private, max-age=86400', 'X-Content-Type-Options' => 'nosniff'];
        if ($where === 'local') {
            $file = storage_path("app/hr/$path");
            abort_unless(is_file($file), 404);

            return response()->file($file, $headers);
        }
        abort_unless($where === 'gd' && GoogleDrive::connected(), 404);
        try {
            $bytes = GoogleDrive::content($path);
        } catch (\Throwable $e) {
            report($e);
            abort(404);
        }

        return response($bytes, 200, $headers + ['Content-Type' => self::MIME[$ext] ?? 'image/jpeg']);
    }

    /** Saves a person's profile photo (null = none) and removes the one it replaces. Used by Profile and HR. */
    public static function setProfilePhoto(int $staff, ?string $data): void
    {
        $new = $data === null ? null : self::saveJpeg($data, 'profile', 400000);
        Hr::syncPeople();
        $profile = DB::table('hr_profiles')->where('staff_id', $staff);
        $old = $profile->value('photo');
        $profile->update(['photo' => $new]);
        self::remove($old);
    }

    /** Removes a replaced profile photo (Drive keeps it in the bin for 30 days). */
    public static function remove(?string $ref): void
    {
        try {
            if ($ref && str_starts_with($ref, 'gd:') && GoogleDrive::connected()) {
                GoogleDrive::trash(substr($ref, 3));
            } elseif ($ref && preg_match('~^local:profile/[a-z0-9-]+\.jpg$~i', $ref)) {
                File::delete(storage_path('app/hr/'.substr($ref, 6)));
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
