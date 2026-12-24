<?php

namespace App\Hr;

use App\Support\GoogleDrive;
use App\Support\Settings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Files of the HR section. Saved as "gd:<Drive id>" or "local:<path in storage/app/hr>", which is outside the website.
 * Selfies and profile photos go to Google Drive (Rental Track / HR) when it is connected. Leave attachments can be
 * medical certificates, so they stay on the server. Everything is opened through HrController, which checks who is asking.
 */
class HrFiles
{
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

    private static function saveLocal(string $path, string $bytes): string
    {
        File::ensureDirectoryExists(dirname(storage_path("app/hr/$path")));
        File::put(storage_path("app/hr/$path"), $bytes);

        return "local:$path";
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
        [$where, $path] = explode(':', $ref.':', 3);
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

        return response($bytes, 200, $headers + ['Content-Type' => 'image/jpeg']);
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
