<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Photo;
use App\Support\GoogleDrive;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/** Photos sent one at a time from a page (camera or device) and kept on Google Drive: service reports and service calls. */
trait KeepsPhotos
{
    /** Upload rules, with messages staff can act on. */
    protected function validatePhoto(Request $request, array $rules): array
    {
        return $request->validate($rules + ['photo' => ['required', 'file', 'image', 'max:15360']], [
            'photo.image' => 'That file is not a photo the app can read. Use a JPG or PNG.',
            'photo.max' => 'That photo is too big (15 MB at most).',
            'photo.uploaded' => 'The photo did not upload. It may be too big.',
        ]);
    }

    /**
     * Puts the request's "photo" on Drive; returns the file id, or the error response to send back.
     *
     * @param  Closure(): string  $folder  the Drive folder id (asked for only once Drive is known to be connected)
     */
    protected function photoToDrive(Request $request, string $name, Closure $folder): string|JsonResponse
    {
        if (! GoogleDrive::connected()) {
            return response()->json(['message' => 'Google Drive is not connected, so photos cannot be saved. An admin can connect it under Settings > Google Drive.'], 422);
        }
        try {
            $file = $request->file('photo');

            return GoogleDrive::upload($file, $name.' - '.now()->format('Ymd-His').'.'.($file->extension() ?: 'jpg'), $folder());
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'Google Drive did not take the photo: '.$e->getMessage()], 502);
        }
    }

    /** Removes the photo; its file goes to the Drive bin (kept 30 days). */
    protected function dropPhoto(Photo $photo): void
    {
        if ($photo->drive_file_id && GoogleDrive::connected()) {
            try {
                GoogleDrive::trash($photo->drive_file_id);
            } catch (Throwable $e) {
                report($e);
            }
        }
        $photo->delete();
    }
}
