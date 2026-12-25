<?php

namespace App\Backup;

use App\Support\GoogleDrive;
use App\Support\Settings;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PDO;
use RuntimeException;
use Throwable;

/**
 * The daily backup on Google Drive (update-100, zul 25 Dec): the whole database plus Excel files, in Rental Track / Backups / <date>.
 * The 3 newest days stay; older ones go to the Drive bin, where Google keeps them 30 more days. A day's folder gets its date
 * as name only when everything is on Drive and checked, and only then are older days removed: a failed backup never costs a good one.
 */
class Backup
{
    public const KEEP = 3;

    /** Longer than this without a good backup, and admins see it on Home. */
    private const LATE_HOURS = 36;

    private const LOCK_SECONDS = 1800;

    private const UNFINISHED = ' (not finished)';

    /**
     * The last good backup and the last attempt.
     *
     * @return array{ok?: array{at: string, folder: string, files: array<string, int>, rows: int}, tried?: array{at: string, state: string, error?: string}, days?: list<string>}
     */
    public static function status(): array
    {
        return json_decode((string) Settings::get('backup_status'), true) ?: [];
    }

    private static function save(array $values): void
    {
        Settings::set('backup_status', json_encode($values + self::status(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'system');
    }

    public static function running(): bool
    {
        $t = self::status()['tried'] ?? null;

        return $t && $t['state'] === 'running' && Carbon::parse($t['at'])->diffInSeconds(now()) < self::LOCK_SECONDS;
    }

    public static function doneToday(): bool
    {
        $ok = self::status()['ok'] ?? null;

        return $ok && Carbon::parse($ok['at'])->isToday();
    }

    /** What went wrong the last time, or null. A run that never reported back was stopped by the server. */
    public static function problem(): ?string
    {
        $t = self::status()['tried'] ?? null;
        if (! $t || $t['state'] === 'ok' || self::running()) {
            return null;
        }

        return $t['error'] ?? 'The server stopped the backup before it was finished.';
    }

    /** For admins on Home, when there is no recent backup. */
    public static function warning(): ?string
    {
        if (! GoogleDrive::connected()) {
            return 'Daily backup is not running: Google Drive is not connected.';
        }
        $ok = self::status()['ok'] ?? null;
        if (! $ok) {
            return 'There is no backup on Google Drive yet.';
        }
        $at = Carbon::parse($ok['at']);

        return $at->diffInHours(now()) > self::LATE_HOURS ? 'The last backup on Google Drive is from '.$at->format('j M, g:i A').'.' : null;
    }

    /** Makes a backup now. Throws when it could not be finished; the reason is also kept for the Settings page. */
    public static function run(): void
    {
        $lock = Cache::lock('backup', self::LOCK_SECONDS);
        if (! $lock->get()) {
            throw new RuntimeException('A backup is already running.');
        }
        @set_time_limit(self::LOCK_SECONDS);
        $started = now();
        $tmp = storage_path('app/backup-tmp'); // outside the website
        try {
            self::save(['tried' => ['at' => $started->toDateTimeString(), 'state' => 'running']]);
            GoogleDrive::check();
            File::deleteDirectory($tmp); // left by a run the server stopped
            File::ensureDirectoryExists($tmp, 0700);
            [$files, $rows] = self::build($tmp, $started->toDateString());
            [$folder, $days] = self::send($files, $started->toDateString());
            self::save([
                'ok' => ['at' => $started->toDateTimeString(), 'folder' => $folder, 'files' => array_map('filesize', $files), 'rows' => $rows],
                'tried' => ['at' => $started->toDateTimeString(), 'state' => 'ok'],
                'days' => $days,
            ]);
        } catch (Throwable $e) {
            self::save(['tried' => ['at' => $started->toDateTimeString(), 'state' => 'failed', 'error' => self::reason($e)]]);
            throw $e;
        } finally {
            File::deleteDirectory($tmp);
            $lock->release();
        }
    }

    /** @return array{array<string, string>, int} name on Drive => path on the server, and the number of records */
    private static function build(string $dir, string $day): array
    {
        // Its own connection, so all files show the same moment and rows are read one by one.
        config(['database.connections.backup' => config('database.connections.'.config('database.default'))]);
        $db = DB::connection('backup')->getPdo();
        try {
            $db->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
            $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
            $db->exec('SET SESSION group_concat_max_len = 100000');
            $db->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
            $done = DatabaseDump::write($db, "$dir/database.sql.gz");

            return [["Database $day.sql.gz" => "$dir/database.sql.gz"] + ExcelExport::write($db, $dir, $day), $done['rows']];
        } finally {
            unset($db);
            DB::purge('backup');
        }
    }

    /** @param array<string, string> $files @return array{string, list<string>} the day's folder and the days now on Drive */
    private static function send(array $files, string $day): array
    {
        $parent = GoogleDrive::folder('Backups', GoogleDrive::folder('Rental Track'));
        foreach (GoogleDrive::folders($parent)[$day.self::UNFINISHED] ?? [] as $id) {
            GoogleDrive::trash($id); // an earlier try today: start clean, so no file is there twice
        }
        $folder = GoogleDrive::folder($day.self::UNFINISHED, $parent);
        foreach ($files as $name => $path) {
            $mime = str_ends_with($name, '.xlsx') ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'application/gzip';
            retry([2000, 10000], fn () => GoogleDrive::uploadFile($path, $name, $mime, $folder), 0, function (Throwable $e) {
                if ($e instanceof RequestException && $e->response->status() === 401) {
                    Cache::forget('drive_access_token'); // a new one is asked for on the next try
                }

                return ! self::full($e);
            });
        }
        GoogleDrive::rename($folder, $day);

        return [$folder, self::tidy($parent, $folder, $day)];
    }

    /** Moves everything but the newest days to the Drive bin. @return list<string> the days that stay, newest first */
    private static function tidy(string $parent, string $folder, string $day): array
    {
        $keep = [$day => $folder];
        try {
            $all = GoogleDrive::folders($parent);
            krsort($all);
            foreach ($all as $name => $ids) {
                $isDay = (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $name);
                foreach ($ids as $id) {
                    if ($id === $folder) {
                        continue;
                    }
                    if ($isDay && ! isset($keep[$name]) && count($keep) < self::KEEP) {
                        $keep[$name] = $id;
                    } elseif ($isDay || str_ends_with($name, self::UNFINISHED)) { // anything else someone puts there stays
                        GoogleDrive::trash($id);
                    }
                }
            }
        } catch (Throwable $e) {
            report($e); // today's backup is safe; the next one tidies up
        }
        krsort($keep);

        return array_keys($keep);
    }

    private static function full(Throwable $e): bool
    {
        return $e instanceof RequestException && $e->response->json('error.errors.0.reason') === 'storageQuotaExceeded';
    }

    private static function reason(Throwable $e): string
    {
        return self::full($e) ? 'Google Drive is full. Free some space or buy more storage.' : Str::limit($e->getMessage(), 400);
    }
}
