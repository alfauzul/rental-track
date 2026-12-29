<?php

namespace App\Hr;

use App\Support\ServerFiles;
use DateTimeInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use OpenSpout\Reader\XLSX\Reader;
use Throwable;

/**
 * The Excel "Timecard Report" of the office attendance clock (update-152). The clock has no API, so an admin or Service Supervisor
 * uploads the file; each day's first and last punch then show next to the timesheet. Only people who submit timesheets are kept,
 * found by their full name (zul). A later upload replaces the days it has.
 */
class ClockFile
{
    private const COLUMNS = ['name' => 'person name', 'date' => 'date', 'in' => 'clock in', 'out' => 'clock out'];

    private const MAX_ROWS = 50000;

    /** Minutes taken off the duration for the break (zul, 29 Dec 2026), on stays longer than BREAK_AFTER: a Saturday morning has no break. */
    private const BREAK = 60;

    private const BREAK_AFTER = 300;

    /**
     * Reads the file. @return list<array{name: string, date: string, in: ?string, out: ?string}> times as HH:MM:SS
     *
     * @throws InvalidArgumentException with a message for the person
     */
    public static function read(string $path): array
    {
        $reader = new Reader;
        $rows = [];
        $at = null; // column of each heading
        try {
            $reader->open($path);
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $line => $row) {
                    $cells = $row->toArray();
                    if ($at === null) {
                        $at = self::headings($cells);
                    } elseif (($name = trim(self::text($cells[$at['name']] ?? ''))) !== '') {
                        if (count($rows) >= self::MAX_ROWS) {
                            throw new InvalidArgumentException('This file has too many rows. Export a shorter period.');
                        }
                        $rows[] = ['name' => $name, 'date' => self::date($cells[$at['date']] ?? '', $line),
                            'in' => self::time($cells[$at['in']] ?? '', $line), 'out' => self::time($cells[$at['out']] ?? '', $line)];
                    }
                }
                break; // the report is the first sheet
            }
        } catch (InvalidArgumentException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);
            throw new InvalidArgumentException('This file could not be read. Upload the Excel file (.xlsx) exactly as the attendance clock exports it.');
        } finally {
            $reader->close();
        }
        if ($at === null) {
            throw new InvalidArgumentException('This is not a Timecard Report: the columns Person Name, Date, Clock In and Clock Out were not found.');
        }

        return $rows ?: throw new InvalidArgumentException('This file has no attendance rows.');
    }

    /** @return array<string, int>|null */
    private static function headings(array $cells): ?array
    {
        $names = array_map(fn ($c) => self::key(self::text($c)), $cells);
        $at = array_map(fn ($h) => array_search($h, $names, true), self::COLUMNS);

        return in_array(false, $at, true) ? null : $at;
    }

    private static function text(mixed $v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }

    /** The clock writes 29/12/2026; a file saved again in Excel can hold a real date. */
    private static function date(mixed $v, int $line): string
    {
        if ($v instanceof DateTimeInterface) {
            return $v->format('Y-m-d');
        }
        $s = trim(self::text($v));
        if (preg_match('~^(\d{1,2})/(\d{1,2})/(\d{4})$~', $s, $m) && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        }
        if (preg_match('~^(\d{4})-(\d{2})-(\d{2})$~', $s, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return $s;
        }
        throw new InvalidArgumentException("Row $line: \"".mb_substr($s, 0, 40).'" is not a date the app can read (day/month/year). Nothing was saved.');
    }

    private static function time(mixed $v, int $line): ?string
    {
        if ($v instanceof DateTimeInterface) {
            return $v->format('H:i:s');
        }
        if ($v instanceof \DateInterval) {
            return $v->format('%H:%I:%S');
        }
        $s = trim(self::text($v));
        if (in_array($s, ['', '-', '--'], true)) {
            return null;
        }
        if (preg_match('~^([01]?\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?$~', $s, $m)) {
            return sprintf('%02d:%02d:%02d', $m[1], $m[2], $m[3] ?? 0);
        }
        throw new InvalidArgumentException("Row $line: \"".mb_substr($s, 0, 40).'" is not a time the app can read. Nothing was saved.');
    }

    /** Names match on every letter, whatever the capitals and spaces. */
    private static function key(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? $name));
    }

    /** Reads an upload, saves the days of the people it matches and keeps the file. @return int id in hr_clock_uploads */
    public static function import(UploadedFile $file, string $by): int
    {
        $rows = self::read($file->getRealPath());
        Hr::syncPeople();
        $active = [];
        foreach (Hr::rows('SELECT id,full_name,needs_timesheet FROM hr_people WHERE active=1 ORDER BY full_name') as $p) {
            $active[self::key($p['full_name'])][] = $p;
        }
        $days = $names = [];
        foreach ($rows as $r) {
            $k = self::key($r['name']);
            $names[$k] ??= $r['name'];
            if (isset($days[$k][$r['date']])) { // the same day twice: first in, last out
                $old = $days[$k][$r['date']];
                $r['in'] = min(array_filter([$old['in'], $r['in']]) ?: [null]);
                $r['out'] = max(array_filter([$old['out'], $r['out']]) ?: [null]);
            }
            $days[$k][$r['date']] = $r;
        }
        $result = ['matched' => [], 'other' => [], 'missing' => []];
        $save = [];
        foreach ($names as $k => $name) {
            $found = $active[$k] ?? [];
            if (count($found) === 1 && Hr::needsTimesheet($found[0])) {
                $save[(int) $found[0]['id']] = $days[$k];
                $result['matched'][] = ['name' => $found[0]['full_name'],
                    'days' => count(array_filter($days[$k], fn ($d) => $d['in'] || $d['out'])), 'none' => count(array_filter($days[$k], fn ($d) => ! $d['in'] && ! $d['out']))];
            } else {
                $result['other'][] = ['name' => $name, 'why' => match (true) {
                    ! $found => 'unknown',
                    count($found) > 1 => 'twice',
                    default => 'no_timesheet',
                }];
            }
        }
        foreach ($active as $k => $people) {
            foreach ($people as $p) {
                if (Hr::needsTimesheet($p) && ! isset($names[$k])) {
                    $result['missing'][] = $p['full_name'];
                }
            }
        }
        $dates = array_column($rows, 'date');
        $stored = HrFiles::saveClockFile($file);
        $id = DB::transaction(function () use ($file, $by, $save, $result, $dates, $stored) {
            $id = DB::table('hr_clock_uploads')->insertGetId(['file_name' => mb_substr($file->getClientOriginalName(), 0, 200), 'file' => $stored, 'uploaded_by' => $by, 'uploaded_at' => now(),
                'from_date' => min($dates), 'to_date' => max($dates), 'result' => json_encode($result, JSON_UNESCAPED_UNICODE)]);
            foreach ($save as $user => $list) {
                DB::table('hr_clock_days')->where('user_id', $user)->whereIn('work_date', array_keys($list))->delete();
                DB::table('hr_clock_days')->insert(array_values(array_map(fn ($d) => ['user_id' => $user, 'work_date' => $d['date'], 'in_time' => $d['in'], 'out_time' => $d['out'], 'upload_id' => $id],
                    array_filter($list, fn ($d) => $d['in'] || $d['out']))));
            }

            return $id;
        });
        ServerFiles::trySend('clock', $id);

        return $id;
    }

    /** @param list<int|string> $people @return array<int, array<string, array{in: ?string, out: ?string, min: ?int, brk: bool}>> person => date => times (HH:MM), minutes between them without the break, and whether a break was taken off */
    public static function days(array $people, string $from, string $to): array
    {
        $by = [];
        foreach (DB::table('hr_clock_days')->whereIn('user_id', array_unique($people))->whereBetween('work_date', [$from, $to])->get() as $r) {
            $min = null;
            if ($r->in_time && $r->out_time) {
                $s = strtotime("1970-01-02 $r->out_time") - strtotime("1970-01-02 $r->in_time");
                $min = intdiv($s < 0 ? $s + 86400 : $s, 60); // out before in: a night shift that ended the next morning
            }
            $brk = $min !== null && $min > self::BREAK_AFTER;
            $by[$r->user_id][$r->work_date] = ['in' => $r->in_time ? substr($r->in_time, 0, 5) : null, 'out' => $r->out_time ? substr($r->out_time, 0, 5) : null, 'min' => $brk ? $min - self::BREAK : $min, 'brk' => $brk];
        }

        return $by;
    }

    /** The last day the uploaded files cover. */
    public static function lastDate(): ?string
    {
        return DB::table('hr_clock_uploads')->max('to_date');
    }
}
