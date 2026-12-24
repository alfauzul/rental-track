<?php

namespace App\Support;

use App\Models\ServiceCall;
use App\Models\Vehicle;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Moves the documents that still sit in Glide's own storage to the company Google Drive (update-93, zul 17 Dec: "transfer
 * to my google drive, all documents"), so the Glide subscription can end. Table glide_files holds one row per file.
 * A record's link changes only after its file is on Drive and checked, so stopping halfway loses nothing.
 */
class GlideMove
{
    public const HOST = 'https://storage.googleapis.com/glide-prod.appspot.com/';

    /** Sent to Google in parts of this size: a file of any size needs little memory and can go on in a later request. */
    private const PART = 8 * 1024 * 1024;

    private const TRIES = 3;

    /** Columns that hold one link each. */
    private const LINKS = [
        'machines' => ['pma_certificate_url', 'operator_manual_url', 'parts_manual_url', 'service_manual_url'],
        'inspection_reports' => ['inspected_signature_url', 'checked_signature_url'],
        'service_calls' => ['photo_before_url', 'photo_after_url'],
        'staff' => ['signature_url'],
    ];

    public static function ready(): bool
    {
        return Schema::hasTable('glide_files');
    }

    /** Lists every Glide link found in the records. Links to a file that has moved already (an old form saved late) are corrected. */
    public static function collect(): void
    {
        $found = [];
        $add = function (?string $url, array $folder, string $name) use (&$found) {
            if ($url && str_starts_with($url, self::HOST)) {
                $ext = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
                $found[$url] ??= ['url' => $url, 'folder' => json_encode($folder, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'name' => Str::limit($name, 230, '').($ext !== '' ? '.'.$ext : '')];
            }
        };
        $glide = self::HOST.'%';

        $docs = ['pma_certificate_url' => 'PMA certificate', 'operator_manual_url' => 'Operator manual',
            'parts_manual_url' => 'Parts manual', 'service_manual_url' => 'Service manual'];
        foreach ($docs as $col => $doc) {
            // One manual is often used by several machines: that one goes to Manuals, under the model's name.
            foreach (DB::table('machines')->where($col, 'like', $glide)->orderBy('id')->get(['unit_id', 'model', $col])->groupBy($col) as $url => $group) {
                $m = $group->first();
                $group->count() > 1
                    ? $add($url, ['Manuals'], ($m->model ?: $m->unit_id).' - '.$doc)
                    : $add($url, ['Machines', $m->unit_id], $m->unit_id.' - '.$doc);
            }
        }
        foreach (['inspected' => 'Inspected by', 'checked' => 'Checked by'] as $who => $label) {
            $col = $who.'_signature_url';
            foreach (DB::table('inspection_reports as r')->leftJoin('machines as m', 'm.id', '=', 'r.machine_id')->where("r.$col", 'like', $glide)
                ->orderBy('r.id')->get(["r.$col as url", 'r.report_no', 'm.unit_id']) as $r) {
                $add($r->url, [...self::machine($r->unit_id), 'Signatures'], $r->report_no.' - '.$label);
            }
        }
        foreach (ServiceCall::PHOTO_SLOTS as $slot => $label) {
            $col = 'photo_'.$slot.'_url';
            foreach (ServiceCall::with('machine')->where($col, 'like', $glide)->orderBy('id')->get() as $c) {
                $add($c->{$col}, [...self::machine($c->machine?->unit_id), 'Service calls'], $c->number().' - '.$label);
            }
        }
        foreach (Vehicle::whereNotNull('image_urls')->orderBy('id')->get() as $v) {
            foreach (array_values($v->image_urls ?? []) as $i => $url) {
                $add($url, ['Vehicles', $v->plate_no], $v->plate_no.' - Photo '.($i + 1));
            }
        }
        foreach (DB::table('photos as p')->leftJoin('inspection_reports as r', 'r.id', '=', 'p.report_id')->leftJoin('machines as m', 'm.id', '=', 'r.machine_id')
            ->whereNull('p.drive_file_id')->where('p.source_url', 'like', $glide)->orderBy('p.id')
            ->get(['p.id', 'p.source_url', 'p.slot', 'r.report_no', 'm.unit_id']) as $p) {
            $add($p->source_url, [...self::machine($p->unit_id), $p->report_no ?? 'Photos'], ($p->report_no ?? 'Photo').' - '.($p->slot === 'additional' ? 'Additional '.$p->id : $p->slot));
        }
        foreach (DB::table('staff')->where('signature_url', 'like', $glide)->get(['name', 'signature_url']) as $s) {
            $add($s->signature_url, ['Staff signatures'], $s->name);
        }

        foreach (array_chunk($found, 500) as $rows) {
            DB::table('glide_files')->insertOrIgnore($rows);
            foreach (DB::table('glide_files')->where('status', 'moved')->whereIn('url', array_column($rows, 'url'))->get(['url', 'drive_id']) as $f) {
                self::relink($f->url, $f->drive_id);
            }
        }
    }

    /** @return string[] */
    private static function machine(?string $unitId): array
    {
        return $unitId ? ['Machines', $unitId] : ['Other machines'];
    }

    /** @return array{total: int, moved: int, failed: int, waiting: int, mb: int} */
    public static function stats(): array
    {
        $n = DB::table('glide_files')->selectRaw('status, COUNT(*) AS n, COALESCE(SUM(bytes), 0) AS b')->groupBy('status')->get()->keyBy('status');
        $c = fn ($s) => (int) ($n[$s]->n ?? 0);

        return ['total' => $c('moved') + $c('failed') + $c('waiting'), 'moved' => $c('moved'), 'failed' => $c('failed'), 'waiting' => $c('waiting'),
            'mb' => (int) round(($n['moved']->b ?? 0) / 1048576)];
    }

    public static function problems()
    {
        return DB::table('glide_files')->where('status', 'failed')->orderBy('id')->limit(50)->get(['url', 'name', 'error']);
    }

    public static function retry(): void
    {
        DB::table('glide_files')->where('status', 'failed')->update(['status' => 'waiting', 'attempts' => 0, 'error' => null, 'claimed_until' => null]);
    }

    public static function isVideo(string $driveId): bool
    {
        return str_starts_with((string) DB::table('glide_files')->where('drive_id', $driveId)->value('mime'), 'video/');
    }

    /**
     * Moves files for about $seconds. Several calls can run side by side: each file is claimed by one of them.
     * Throws when going on makes no sense (Drive not connected, or full); a problem with one file is noted on that file.
     */
    public static function work(int $seconds): void
    {
        $until = microtime(true) + $seconds;
        while (microtime(true) < $until) {
            GoogleDrive::check(); // before each file, so a lost connection stops the move instead of failing file after file
            if (! $f = self::claim()) {
                break;
            }
            try {
                self::move($f, $until);
            } catch (Throwable $e) {
                self::failed($f, $e);
            }
        }
    }

    private static function claim(): ?object
    {
        $claim = Str::random(40);
        $got = DB::table('glide_files')->where('status', 'waiting')->where(fn ($q) => $q->whereNull('claimed_until')->orWhere('claimed_until', '<', now()))
            ->orderBy('attempts')->orderBy('id')->limit(1)->update(['claim' => $claim, 'claimed_until' => now()->addMinutes(5)]);

        return $got ? DB::table('glide_files')->where('claim', $claim)->first() : null;
    }

    private static function save(object $f, array $values): void
    {
        DB::table('glide_files')->where('id', $f->id)->where('claim', $f->claim)->update($values);
    }

    private static function failed(object $f, Throwable $e): void
    {
        $reason = $e instanceof RequestException ? (string) ($e->response->json('error.errors.0.reason') ?? '') : '';
        if ($reason === 'storageQuotaExceeded') {
            self::save($f, ['claimed_until' => null]);
            throw new RuntimeException('Google Drive is full. Free some space or buy more storage, then press Start again.');
        }
        // Google is busy or the line dropped: the same file is tried again a little later, without counting it as a failure.
        $busy = $e instanceof ConnectionException || str_contains($reason, 'ateLimitExceeded')
            || ($e instanceof RequestException && (in_array($e->response->status(), [401, 429], true) || $e->response->status() >= 500));
        if ($e instanceof RequestException && $e->response->status() === 401) {
            Cache::forget('drive_access_token'); // a new one is asked for next time
        }
        if ($busy && $f->attempts < 20) {
            self::save($f, ['attempts' => $f->attempts + 1, 'claimed_until' => now()->addSeconds(30), 'error' => Str::limit($e->getMessage(), 480)]);
            sleep(app()->runningUnitTests() ? 0 : 2);

            return;
        }
        report($e);
        $tries = $f->attempts + 1;
        self::save($f, ['attempts' => $tries, 'status' => $tries >= self::TRIES ? 'failed' : 'waiting', 'upload_url' => null,
            'claimed_until' => null, 'error' => Str::limit($e->getMessage(), 480)]);
        Cache::forget(self::folderKey($f->folder)); // in case the folder was removed on Drive
    }

    /** Copies one file part by part; when the time is up the rest waits for the next call. */
    private static function move(object $f, float $until): void
    {
        $upload = $f->upload_url;
        $size = $f->bytes;
        $next = 0;
        $done = null;
        if ($upload) {
            $state = GoogleDrive::putPart($upload, '', 0, $size);
            $upload = $state ? $upload : null;
            $next = $state['next'] ?? 0;
            $done = isset($state['id']) ? $state : null;
        }
        $md5 = null;
        while (! $done) {
            $res = Http::timeout(120)->withHeaders(['Range' => sprintf('bytes=%d-%d', $next, $next + self::PART - 1)])->get($f->url);
            if (in_array($res->status(), [403, 404], true)) {
                throw new RuntimeException('Glide no longer has this file ('.$res->status().').');
            }
            $res->throw();
            $bytes = $res->body();
            if ($bytes === '') {
                throw new RuntimeException('The file in Glide is empty.');
            }
            $md5 = self::md5($res->toPsrResponse()->getHeader('x-goog-hash'));
            if (! $upload) {
                $size = preg_match('~/(\d+)$~', $res->header('Content-Range'), $m) ? (int) $m[1] : strlen($bytes);
                $mime = trim(explode(';', $res->header('Content-Type'))[0]) ?: 'application/octet-stream';
                $upload = GoogleDrive::startUpload($f->name, $mime, $size, self::folder($f->folder));
                self::save($f, ['mime' => $mime, 'bytes' => $size, 'upload_url' => $upload]);
            }
            $state = GoogleDrive::putPart($upload, $bytes, $next, $size) ?? throw new RuntimeException('Google Drive dropped the upload.');
            if (isset($state['id'])) {
                $done = $state;
            } else {
                $next = $state['next'];
                if (microtime(true) >= $until) {
                    self::save($f, ['claimed_until' => null]);

                    return;
                }
                self::save($f, ['claimed_until' => now()->addMinutes(5)]);
            }
        }
        // Compared before the link changes, so a damaged copy is never used.
        $md5 ??= self::md5(Http::timeout(30)->head($f->url)->toPsrResponse()->getHeader('x-goog-hash'));
        if ($md5 && $done['md5'] && ! hash_equals($md5, $done['md5'])) {
            GoogleDrive::trash($done['id']);
            throw new RuntimeException('The copy on Google Drive is not the same as the file in Glide.');
        }
        DB::transaction(function () use ($f, $done) {
            self::relink($f->url, $done['id']);
            self::save($f, ['status' => 'moved', 'drive_id' => $done['id'], 'moved_at' => now(), 'upload_url' => null, 'claimed_until' => null, 'error' => null]);
        });
    }

    /** "crc32c=..., md5=<base64>" as hex, or null. @param string[] $headers */
    private static function md5(array $headers): ?string
    {
        return preg_match('~md5=([A-Za-z0-9+/=]+)~', implode(',', $headers), $m) ? bin2hex(base64_decode($m[1])) : null;
    }

    /** Points every record that has this Glide link to the Drive copy. */
    private static function relink(string $url, string $driveId): void
    {
        $link = GoogleDrive::viewLink($driveId);
        foreach (self::LINKS as $table => $cols) {
            foreach ($cols as $col) {
                DB::table($table)->where($col, $url)->update([$col => $link]);
            }
        }
        DB::table('photos')->where('source_url', $url)->whereNull('drive_file_id')->update(['drive_file_id' => $driveId]);
        foreach (Vehicle::where('image_urls', 'like', '%'.basename($url).'%')->lockForUpdate()->get() as $v) {
            $v->update(['image_urls' => array_map(fn ($u) => $u === $url ? $link : $u, $v->image_urls)]);
        }
    }

    private static function folderKey(string $folder): string
    {
        return 'glide-folder:'.md5(GoogleDrive::account().$folder);
    }

    /** The Drive folder's id. One worker at a time looks it up, so two never make the same folder twice. */
    private static function folder(string $folder): string
    {
        return Cache::get(self::folderKey($folder)) ?? Cache::lock('glide-folder', 60)->block(45, fn () => Cache::remember(
            self::folderKey($folder), now()->addDay(), fn () => GoogleDrive::path(json_decode($folder, true))));
    }
}
