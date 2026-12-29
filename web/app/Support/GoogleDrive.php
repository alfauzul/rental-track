<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Google Drive for the company Gmail account, through plain REST calls (no extra package).
 * An admin connects once (OAuth, drive.file scope: the app only sees files it made). The refresh
 * token is kept encrypted in app_settings. Files sit under "Rental Track/Machines/<unit ID>/".
 */
class GoogleDrive
{
    public const SCOPE = 'https://www.googleapis.com/auth/drive.file';

    private const API = 'https://www.googleapis.com/drive/v3';

    private const UPLOAD = 'https://www.googleapis.com/upload/drive/v3/files';

    public static function configured(): bool
    {
        return filled(config('services.google.client_id')) && filled(config('services.google.client_secret'));
    }

    public static function connected(): bool
    {
        return self::configured() && filled(Settings::get('drive_refresh_token'));
    }

    public static function account(): ?string
    {
        return Settings::get('drive_account');
    }

    public static function redirectUri(): string
    {
        return route('settings.drive.callback');
    }

    public static function authUrl(string $state): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => config('services.google.client_id'), 'redirect_uri' => self::redirectUri(), 'response_type' => 'code',
            'scope' => self::SCOPE.' email', 'access_type' => 'offline', 'prompt' => 'consent', 'state' => $state,
        ]);
    }

    /** Exchanges the code from Google's consent page; keeps the refresh token and the account email. */
    public static function connect(string $code, string $by): void
    {
        $res = Http::asForm()->post('https://oauth2.googleapis.com/token', [
            'code' => $code, 'client_id' => config('services.google.client_id'), 'client_secret' => config('services.google.client_secret'),
            'redirect_uri' => self::redirectUri(), 'grant_type' => 'authorization_code',
        ]);
        if (! $res->ok() || blank($res->json('refresh_token'))) {
            throw new RuntimeException('Google did not accept the sign-in ('.($res->json('error_description') ?? $res->json('error') ?? $res->status()).').');
        }
        Cache::put('drive_access_token', $res->json('access_token'), now()->addSeconds(max(60, (int) $res->json('expires_in', 3600) - 120)));
        $email = Http::withToken($res->json('access_token'))->get('https://www.googleapis.com/oauth2/v3/userinfo')->json('email');
        Settings::set('drive_refresh_token', Crypt::encryptString($res->json('refresh_token')), $by);
        Settings::set('drive_account', $email, $by);
        Settings::set('drive_root_folder', null, $by);
        Settings::set('drive_machines_folder', null, $by);
    }

    public static function disconnect(string $by): void
    {
        foreach (['drive_refresh_token', 'drive_account', 'drive_root_folder', 'drive_machines_folder'] as $k) {
            Settings::set($k, null, $by);
        }
        Cache::forget('drive_access_token');
    }

    private static function token(): string
    {
        if (! self::connected()) {
            throw new RuntimeException('Google Drive is not connected. An admin can connect it under Settings > Google Drive.');
        }

        return Cache::remember('drive_access_token', now()->addMinutes(50), function () {
            $res = Http::asForm()->post('https://oauth2.googleapis.com/token', [
                'client_id' => config('services.google.client_id'), 'client_secret' => config('services.google.client_secret'),
                'refresh_token' => Crypt::decryptString(Settings::get('drive_refresh_token')), 'grant_type' => 'refresh_token',
            ]);
            if (! $res->ok()) {
                throw new RuntimeException('Google Drive refused the saved sign-in ('.($res->json('error') ?? $res->status()).'). An admin should connect Drive again.');
            }

            return $res->json('access_token');
        });
    }

    private static function api()
    {
        return Http::withToken(self::token())->timeout(120);
    }

    /** The folder's id under $parent ('root' = My Drive), made when missing. */
    public static function folder(string $name, string $parent = 'root'): string
    {
        $q = sprintf("name = '%s' and mimeType = 'application/vnd.google-apps.folder' and '%s' in parents and trashed = false",
            str_replace(['\\', "'"], ['\\\\', "\\'"], $name), $parent);
        $found = self::api()->get(self::API.'/files', ['q' => $q, 'fields' => 'files(id)', 'pageSize' => 1])->throw()->json('files.0.id');

        return $found ?? self::api()->post(self::API.'/files?fields=id', [
            'name' => $name, 'mimeType' => 'application/vnd.google-apps.folder', 'parents' => [$parent],
        ])->throw()->json('id');
    }

    /** Rental Track / Machines / <unit ID>; the first two are remembered. */
    public static function machineFolder(string $unitId): string
    {
        return self::folder($unitId, self::machinesFolder());
    }

    private static function rootFolder(): string
    {
        $root = Settings::get('drive_root_folder');
        if (! $root) {
            $root = self::folder('Rental Track');
            Settings::set('drive_root_folder', $root, 'system');
        }

        return $root;
    }

    private static function machinesFolder(): string
    {
        $machines = Settings::get('drive_machines_folder');
        if (! $machines) {
            $machines = self::folder('Machines', self::rootFolder());
            Settings::set('drive_machines_folder', $machines, 'system');
        }

        return $machines;
    }

    /** The folder at this path under "Rental Track", e.g. ['Machines', 'EB1', 'Signatures']; missing ones are made. @param string[] $names */
    public static function path(array $names): string
    {
        $id = self::rootFolder();
        foreach (array_values($names) as $i => $name) {
            $id = $i === 0 && $name === 'Machines' ? self::machinesFolder() : self::folder($name, $id);
        }

        return $id;
    }

    /** Uploads a file (resumable upload, so large manuals work too); returns the file id. */
    public static function upload(UploadedFile $file, string $name, string $folderId): string
    {
        $mime = $file->getMimeType() ?: 'application/octet-stream';
        $start = self::api()->withHeaders(['X-Upload-Content-Type' => $mime, 'X-Upload-Content-Length' => (string) $file->getSize()])
            ->post(self::UPLOAD.'?uploadType=resumable', ['name' => $name, 'parents' => [$folderId]])->throw();
        $session = $start->header('Location');
        if (! $session) {
            throw new RuntimeException('Google Drive did not start the upload.');
        }
        $stream = fopen($file->getRealPath(), 'rb');
        try {
            $id = Http::withToken(self::token())->timeout(600)->withBody(\GuzzleHttp\Psr7\Utils::streamFor($stream), $mime)->put($session)->throw()->json('id');
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return $id;
    }

    /** Throws when Drive is not connected or no longer accepts the saved sign-in. */
    public static function check(): void
    {
        self::token();
    }

    /** Opens an upload that is sent in parts (see putPart); returns Google's address for it, good for a week. */
    public static function startUpload(string $name, string $mime, int $size, string $folderId): string
    {
        $url = self::api()->withHeaders(['X-Upload-Content-Type' => $mime, 'X-Upload-Content-Length' => (string) $size])
            ->post(self::UPLOAD.'?uploadType=resumable&fields=id,md5Checksum', ['name' => $name, 'parents' => [$folderId]])->throw()->header('Location');

        return $url ?: throw new RuntimeException('Google Drive did not start the upload.');
    }

    /**
     * Sends one part (every part but the last must be a multiple of 256 KB), or asks how far the upload got when $bytes is ''.
     *
     * @return array{next: int}|array{id: string, md5: ?string}|null where to go on from, the finished file, or null when Google dropped the upload
     */
    public static function putPart(string $uploadUrl, string $bytes, int $from, int $size): ?array
    {
        $range = $bytes === '' ? "bytes */$size" : sprintf('bytes %d-%d/%d', $from, $from + strlen($bytes) - 1, $size);
        $res = Http::withToken(self::token())->withoutRedirecting()->timeout(120)->withHeaders(['Content-Range' => $range])
            ->withBody($bytes, 'application/octet-stream')->put($uploadUrl);
        if ($res->status() === 308) { // more to send; no Range header = nothing received yet
            return ['next' => preg_match('/-(\d+)$/', $res->header('Range'), $m) ? (int) $m[1] + 1 : 0];
        }
        if (in_array($res->status(), [404, 410], true)) {
            return null;
        }

        return ['id' => $res->throw()->json('id'), 'md5' => $res->json('md5Checksum')];
    }

    /** Uploads a file from the server's disk in parts and checks the copy; returns the file id. */
    public static function uploadFile(string $path, string $name, string $mime, string $folderId): string
    {
        $size = filesize($path);
        $url = self::startUpload($name, $mime, $size, $folderId);
        $in = fopen($path, 'rb');
        try {
            for ($next = 0; ;) {
                fseek($in, $next);
                $done = self::putPart($url, (string) fread($in, 8 * 1024 * 1024), $next, $size) ?? throw new RuntimeException('Google Drive dropped the upload.');
                if (isset($done['id'])) {
                    break;
                }
                if ($done['next'] <= $next) {
                    throw new RuntimeException('Google Drive did not take the upload.');
                }
                $next = $done['next'];
            }
        } finally {
            fclose($in);
        }
        $md5 = $done['md5'] ?? self::api()->get(self::API.'/files/'.rawurlencode($done['id']), ['fields' => 'md5Checksum'])->throw()->json('md5Checksum');
        if (! hash_equals(md5_file($path), (string) $md5)) {
            self::trash($done['id']);
            throw new RuntimeException("The copy of $name on Google Drive is damaged.");
        }

        return $done['id'];
    }

    /** The folders in a folder, by name (Drive allows the same name twice). @return array<string, list<string>> name => ids */
    public static function folders(string $parent): array
    {
        $q = sprintf("mimeType = 'application/vnd.google-apps.folder' and '%s' in parents and trashed = false", $parent);
        $found = [];
        foreach (self::api()->get(self::API.'/files', ['q' => $q, 'fields' => 'files(id,name)', 'pageSize' => 1000, 'orderBy' => 'createdTime desc'])->throw()->json('files') as $f) {
            $found[$f['name']][] = $f['id'];
        }

        return $found;
    }

    public static function rename(string $id, string $name): void
    {
        self::api()->patch(self::API.'/files/'.rawurlencode($id), ['name' => $name])->throw();
    }

    public static function folderLink(string $id): string
    {
        return 'https://drive.google.com/drive/folders/'.$id;
    }

    /** Uploads bytes held in memory (photos, report PDFs); returns the file id. */
    public static function uploadBytes(string $bytes, string $name, string $mime, string $folderId): string
    {
        $start = self::api()->withHeaders(['X-Upload-Content-Type' => $mime, 'X-Upload-Content-Length' => (string) strlen($bytes)])
            ->post(self::UPLOAD.'?uploadType=resumable', ['name' => $name, 'parents' => [$folderId]])->throw();
        $session = $start->header('Location');
        if (! $session) {
            throw new RuntimeException('Google Drive did not start the upload.');
        }

        return Http::withToken(self::token())->timeout(300)->withBody($bytes, $mime)->put($session)->throw()->json('id');
    }

    /** Rental Track / Machines / <unit ID> / <report no.> for a service report's photos and PDF. */
    public static function reportFolder(string $unitId, string $reportNo): string
    {
        return self::folder($reportNo, self::machineFolder($unitId));
    }

    /** Rental Track / Client machines / <report no.> for reports on a client's own machine (update-46). */
    public static function clientReportFolder(string $reportNo): string
    {
        return self::folder($reportNo, self::clientFolder());
    }

    /** Rental Track / Client machines. */
    public static function clientFolder(): string
    {
        return self::folder('Client machines', self::rootFolder());
    }

    /** Moves a file or folder into another folder, under a new name. */
    public static function moveTo(string $id, string $name, string $from, string $to): void
    {
        $parents = $from === $to ? '' : '?'.http_build_query(['addParents' => $to, 'removeParents' => $from]);
        self::api()->patch(self::API.'/files/'.rawurlencode($id).$parents, ['name' => $name])->throw();
    }

    /** Rental Track / Vehicles / <plate no.> for vehicle photos (update-59). */
    public static function vehicleFolder(string $plateNo): string
    {
        return self::folder($plateNo, self::folder('Vehicles', self::rootFolder()));
    }

    /** A file's bytes (small files only, e.g. photos for a PDF). */
    public static function content(string $id): string
    {
        return Http::withToken(self::token())->timeout(120)->get(self::API.'/files/'.rawurlencode($id), ['alt' => 'media'])->throw()->body();
    }

    /** Moves a file to the Drive bin (it can still be restored there for 30 days). */
    public static function trash(string $id): void
    {
        self::api()->patch(self::API.'/files/'.rawurlencode($id), ['trashed' => true])->throw();
    }

    /** Name, type and size of a file the app can see, or null. */
    public static function meta(string $id): ?array
    {
        $res = self::api()->get(self::API.'/files/'.rawurlencode($id), ['fields' => 'name,mimeType,size']);

        return $res->ok() ? $res->json() : null;
    }

    /** The file's bytes as a stream response from Google; $range is an HTTP Range value for a part of it. */
    public static function download(string $id, ?string $range = null)
    {
        return Http::withToken(self::token())->withHeaders($range ? ['Range' => $range] : [])->withOptions(['stream' => true])->timeout(300)
            ->get(self::API.'/files/'.rawurlencode($id), ['alt' => 'media'])->throw();
    }

    public static function viewLink(string $id): string
    {
        return 'https://drive.google.com/file/d/'.$id.'/view';
    }

    /** The Drive file id in a drive.google.com link, or null. */
    public static function idFrom(?string $url): ?string
    {
        return $url && preg_match('~^https://drive\.google\.com/(?:file/d/|open\?id=)([A-Za-z0-9_-]{10,})~', $url, $m) ? $m[1] : null;
    }
}
