<?php

namespace App\Hr;

use App\Models\Staff;
use App\Support\EmailNotices;
use App\Support\Notify;
use DateTime;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Rules of the HR section (update-64), taken over from the separate HR App: who is in HR, work times,
 * overtime split, the leave year, and time off that turns into leave.
 *
 * Everyone signs in with their Rental Track account. hr_profiles adds what HR needs (HR role, supervisor,
 * work time, join date). HR admins are the people with Edit on the HR Admin access level (update-81, set in
 * the staff form); view hr_people gives them role 'admin'. No role has it by default, not even Rental Track
 * admins, because HR admins see everyone's leave and medical records.
 */
class Hr
{
    public const LEAVE_LABEL = ['annual' => 'annual', 'compassionate' => 'compassionate', 'exam' => 'exam', 'maternity' => 'maternity',
        'nonpay' => 'non-pay', 'emergency' => 'emergency', 'medical' => 'medical', 'hospitalization' => 'hospitalization'];

    public const OPTION_KINDS = ['activity', 'site', 'owner'];

    /** The HR Admin tabs (as in hr.js), in order. Work time and Activity types are on the Settings page (update-82). */
    public const ADMIN_TABS = ['staff', 'hol', 'sum', 'rep', 'end', 'mail', 'audit'];

    /** HR Admin tabs that people with View cannot open (zul, 23 Dec 2026). People with Edit open them all. */
    public const EDIT_ONLY_TABS = ['staff', 'hol', 'mail'];

    /** Leave years already worked out in this request. */
    private static array $years = [];

    public static function flush(): void
    {
        self::$years = [];
    }

    // ---- Small helpers ---------------------------------------------------------------------------

    /** Stops the request with a message for the person. */
    public static function fail(string $message, int $status = 422, array $extra = []): never
    {
        throw new HttpResponseException(response()->json(['error' => $message] + $extra, $status));
    }

    /** @return list<array<string, mixed>> */
    public static function rows(string $sql, array $bind = []): array
    {
        return array_map(fn ($r) => (array) $r, DB::select($sql, $bind));
    }

    public static function row(string $sql, array $bind = []): ?array
    {
        return self::rows($sql, $bind)[0] ?? null;
    }

    /** First column of the first row, or null. */
    public static function value(string $sql, array $bind = []): mixed
    {
        $r = self::row($sql, $bind);

        return $r ? reset($r) : null;
    }

    public static function num(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }

    public static function niceDate(string $d): string
    {
        return date('j M Y', strtotime($d));
    }

    public static function niceTime(string $t): string
    {
        return date('g:i A', strtotime($t));
    }

    // ---- People ----------------------------------------------------------------------------------

    /** Accounts added since the last look get an HR profile ("View only" ones start outside HR). */
    public static function syncPeople(): void
    {
        DB::statement("INSERT IGNORE INTO hr_profiles (staff_id, in_hr, work_type)
            SELECT s.id, s.role <> 'view_only', IF(s.role = 'service', 'workshop', 'office') FROM staff s
            WHERE NOT EXISTS (SELECT 1 FROM hr_profiles p WHERE p.staff_id = s.id)");
    }

    /** The person's HR record (table view hr_people), or null when they are not in HR. */
    public static function person(Staff $staff): ?array
    {
        $attrs = request()->attributes;
        $key = 'hr-person-'.$staff->id;
        if (! $attrs->has($key)) {
            try {
                if (! DB::table('hr_profiles')->where('staff_id', $staff->id)->exists()) {
                    self::syncPeople();
                }
                $attrs->set($key, self::row('SELECT * FROM hr_people WHERE id = ? AND active = 1', [$staff->id]));
            } catch (\Throwable $e) {
                // Before update-64-hr.sql has been run, the rest of the app must keep working.
                Log::error('HR: '.$e->getMessage());
                $attrs->set($key, null);
            }
        }

        return $attrs->get($key);
    }

    public static function isMember(Staff $staff): bool
    {
        return self::person($staff) !== null;
    }

    public static function isBoss(Staff $staff): bool
    {
        return in_array(self::person($staff)['role'] ?? '', ['supervisor', 'admin'], true);
    }

    public static function isAdmin(Staff $staff): bool
    {
        return (self::person($staff)['role'] ?? '') === 'admin';
    }

    /** The HR Admin tabs a row of hr_people may open: all with Edit, all but EDIT_ONLY_TABS with View. @return list<string> */
    public static function adminTabs(?array $person): array
    {
        return match (true) {
            ($person['role'] ?? '') === 'admin' => self::ADMIN_TABS,
            ($person['hr_admin'] ?? 'none') === 'view' => array_values(array_diff(self::ADMIN_TABS, self::EDIT_ONLY_TABS)),
            default => [],
        };
    }

    /** May open the HR Admin page, to look or to change. */
    public static function seesAdmin(Staff $staff): bool
    {
        return self::adminTabs(self::person($staff)) !== [];
    }

    /** False for people HR has set to not submit timesheets (update-79), and for people outside HR. */
    public static function submitsTimesheets(Staff $staff): bool
    {
        $p = self::person($staff);

        return $p !== null && self::needsTimesheet($p);
    }

    /** The same, for a row of hr_people. */
    public static function needsTimesheet(array $person): bool
    {
        return (bool) ($person['needs_timesheet'] ?? true);
    }

    /** Has the Timesheet page in the menus. It only shows the person's own timesheets (zul, 24 Dec 2026); those of others are in Monthly summary. */
    public static function opensTimesheets(Staff $staff): bool
    {
        return self::submitsTimesheets($staff);
    }

    /** SQL condition on hr_people u: the people whose requests $me may see and decide. */
    public static function scope(array $me): string
    {
        return $me['role'] === 'admin' ? '1=1' : 'u.supervisor_id='.(int) $me['id'];
    }

    /**
     * SQL condition on hr_people u: the people whose requests wait for $me, by their supervisor as set now (zul, 25 Dec 2026).
     * HR admins also get those without a supervisor who can decide, the same people as in approversOf().
     */
    public static function ownTeam(array $me): string
    {
        $mine = 'u.supervisor_id='.(int) $me['id'];

        return $me['role'] === 'admin'
            ? "($mine OR NOT EXISTS (SELECT 1 FROM hr_people s WHERE s.id=u.supervisor_id AND s.id<>u.id AND s.active=1 AND s.role<>'staff'))"
            : $mine;
    }

    /** Items waiting for this person's decision. */
    public static function approvals(?array $me): int
    {
        if (! $me || $me['role'] === 'staff') {
            return 0;
        }
        $n = 0;
        foreach (['hr_timesheets', 'hr_leaves', 'hr_timeoffs'] as $t) {
            $n += (int) self::value("SELECT COUNT(*) FROM $t x JOIN hr_people u ON u.id=x.user_id WHERE x.status='pending' AND u.id<>? AND ".self::ownTeam($me), [$me['id']]);
        }

        return $n;
    }

    /** Other people only see a general label for sensitive leave types. */
    public static function maskType(string $type): string
    {
        return in_array($type, ['annual', 'nonpay', 'emergency'], true) ? $type : 'other';
    }

    public static function audit(int $by, string $action, string $target, ?int $id, string $detail): void
    {
        DB::table('hr_audit_log')->insert(['at' => now(), 'actor_id' => $by, 'action' => $action, 'target' => $target,
            'target_id' => $id, 'detail' => mb_substr($detail, 0, 500)]);
    }

    // ---- Work time -------------------------------------------------------------------------------

    /** @return array<string, string> code => label */
    public static function workTypes(): array
    {
        return array_column(self::rows('SELECT code,label FROM hr_worktypes ORDER BY sort,label'), 'label', 'code');
    }

    /** One work time: a schedule for each weekday (1 = Monday ... 7 = Sunday). */
    public static function workTime(string $type): array
    {
        $days = [];
        foreach (self::rows('SELECT * FROM hr_worktime_days WHERE work_type=? ORDER BY dow', [$type]) as $r) {
            $days[(int) $r['dow']] = ['work' => (int) $r['is_work'], 'start_time' => substr($r['start_time'], 0, 5), 'end_time' => substr($r['end_time'], 0, 5),
                'break_min' => (int) $r['break_min'], 'normal_hours' => (float) $r['normal_hours']];
        }

        return ['work_type' => $type, 'label' => self::workTypes()[$type] ?? $type, 'days' => $days,
            'workdays' => implode(',', array_keys(array_filter($days, fn ($d) => $d['work'])))];
    }

    public static function holidays(): array
    {
        return self::rows('SELECT hdate,name FROM hr_holidays ORDER BY hdate');
    }

    /** @return array<string, string> date => name */
    public static function holidayMap(): array
    {
        return array_column(self::holidays(), 'name', 'hdate');
    }

    public static function locked(string $date): bool
    {
        return self::row('SELECT 1 FROM hr_month_locks WHERE ym=?', [substr($date, 0, 7)]) !== null;
    }

    /**
     * A day's hours as [normal, 1.5x, 2.0x]: all 2.0x on a holiday, all 1.5x on a day off,
     * otherwise normal up to that day's normal hours and 1.5x beyond.
     */
    public static function split(string $date, float $hours, array $workTime, array $holidays): array
    {
        $dow = (int) date('N', strtotime($date));
        if (isset($holidays[$date])) {
            return [0.0, 0.0, $hours];
        }
        if (! in_array((string) $dow, explode(',', $workTime['workdays']), true)) {
            return [0.0, $hours, 0.0];
        }
        $n = min($hours, (float) ($workTime['days'][$dow]['normal_hours'] ?? 0));

        return [$n, $hours - $n, 0.0];
    }

    /** One person's timesheet days in a month (drafts left out) and the approved totals. */
    public static function month(int $id, int $y, int $m): array
    {
        $w = self::workTime((string) self::value('SELECT work_type FROM hr_people WHERE id=?', [$id]));
        $hol = self::holidayMap();
        $s = sprintf('%04d-%02d-01', $y, $m);
        $rows = self::rows("SELECT id,work_date,hours,status,notes FROM hr_timesheets WHERE user_id=? AND work_date BETWEEN ? AND ? AND status<>'draft' ORDER BY work_date",
            [$id, $s, date('Y-m-t', strtotime($s))]);
        $t = ['total' => 0, 'n' => 0, 'x15' => 0, 'x2' => 0];
        foreach ($rows as &$r) {
            [$r['n'], $r['x15'], $r['x2']] = self::split($r['work_date'], (float) $r['hours'], $w, $hol);
            if ($r['status'] === 'approved') {
                $t['total'] += (float) $r['hours'];
                $t['n'] += $r['n'];
                $t['x15'] += $r['x15'];
                $t['x2'] += $r['x2'];
            }
        }

        return ['rows' => $rows, 't' => $t];
    }

    // ---- Leave -----------------------------------------------------------------------------------

    /** Approved leave days starting in a period; $cond is a fixed SQL condition on type. */
    public static function leaveDays(int $id, string $cond, string $from, string $to): float
    {
        return (float) self::value("SELECT COALESCE(SUM(days),0) FROM hr_leaves WHERE user_id=? AND status='approved' AND ($cond) AND start_date BETWEEN ? AND ?", [$id, $from, $to]);
    }

    /** Entitled days by service at 1 January: under 5 years 14, 5 to 10 years 18, over 10 years 21. @return array{int, bool} days, join date missing */
    public static function entitlement(?string $join, int $y): array
    {
        if (! $join || $join > "$y-01-01") {
            return [14, ! $join];
        }
        $d = (new DateTime($join))->diff(new DateTime("$y-01-01"));
        $mo = $d->y * 12 + $d->m;

        return [($mo > 120 || ($mo === 120 && $d->d > 0)) ? 21 : ($mo >= 60 ? 18 : 14), false];
    }

    /**
     * One leave year for one person, in three groups: entitled (E), accumulated (A), previous year (P).
     * By year end these must be used or are forfeited: all of P, up to 10 days of A, half of E.
     * What is left of A stays accumulated; what is left of E becomes next year's P.
     */
    public static function leaveYear(int $id, int $y): array
    {
        $key = "$id-$y";
        if (isset(self::$years[$key])) {
            return self::$years[$key];
        }
        $join = self::value('SELECT join_date FROM hr_profiles WHERE staff_id=?', [$id]);
        $ov = self::row('SELECT entitled,accumulated,prev,note FROM hr_leave_years WHERE user_id=? AND year=?', [$id, $y])
            ?? ['entitled' => null, 'accumulated' => null, 'prev' => null, 'note' => ''];
        $first = (int) self::value('SELECT COALESCE(MIN(year),?) FROM hr_leave_years WHERE user_id=?', [(int) date('Y'), $id]);
        $autoA = $autoP = 0.0;
        if ($y > $first) {
            $before = self::leaveYear($id, $y - 1);
            $autoA = $before['closeA'];
            $autoP = $before['closeP'];
        }
        [$autoE, $noJoin] = self::entitlement($join, $y);
        $E = (float) ($ov['entitled'] ?? $autoE);
        $A = (float) ($ov['accumulated'] ?? $autoA);
        $P = (float) ($ov['prev'] ?? $autoP);

        // Approved time off adds up through the year: every full 8 hours takes 1 day from annual leave (unpaid once none is left).
        $offHours = (float) self::value("SELECT COALESCE(SUM(hours),0) FROM hr_timeoffs WHERE user_id=? AND status='approved' AND off_date BETWEEN ? AND ?", [$id, "$y-01-01", "$y-12-31"]);
        $offDays = (float) self::blocks($offHours);
        $used = self::leaveDays($id, "type='annual'", "$y-01-01", "$y-12-31") + $offDays;
        $taken = $y > (int) date('Y') ? 0.0 : self::leaveDays($id, "type='annual'", "$y-01-01", min(date('Y-m-d'), "$y-12-31")) + $offDays;

        $rP = $P;
        $rA = min($A, 10.0);
        $rE = $E * 0.5;
        $left = $used;
        $take = function (float $max) use (&$left): float {
            $x = min($left, $max);
            $left -= $x;

            return $x;
        };
        $uP = $take($rP);
        $uA = $take($rA);
        $uE = $take($rE);
        $xA = $take($A - $rA);
        $xE = $take($E - $rE);
        $fP = $rP - $uP;
        $fA = $rA - $uA;
        $fE = $rE - $uE;
        $total = $E + $A + $P;

        return self::$years[$key] = ['year' => $y, 'E' => $E, 'A' => $A, 'P' => $P, 'auto' => ['E' => (float) $autoE, 'A' => $autoA, 'P' => $autoP],
            'ov' => ['E' => $ov['entitled'] !== null, 'A' => $ov['accumulated'] !== null, 'P' => $ov['prev'] !== null], 'note' => (string) $ov['note'], 'nojoin' => $noJoin,
            'total' => $total, 'used' => $used, 'taken' => $taken, 'upcoming' => $used - $taken, 'balance' => $total - $used,
            'to' => ['hours' => $offHours, 'days' => $offDays, 'counter' => $offHours - $offDays * 8, 'unpaid' => min($offDays, max(0.0, $used - $total))],
            'req' => ['P' => $rP, 'A' => $rA, 'E' => $rE], 'cleared' => ['P' => $uP, 'A' => $uA, 'E' => $uE],
            'forfeit' => ['P' => $fP, 'A' => $fA, 'E' => $fE, 'all' => $fP + $fA + $fE],
            'closeA' => max(0.0, $A - $uA - $xA - $fA), 'closeP' => max(0.0, $E - $uE - $xE - $fE)];
    }

    public static function balance(int $id, int $y): array
    {
        $l = self::leaveYear($id, $y);

        return ['total' => $l['total'], 'taken' => $l['taken'], 'upcoming' => $l['upcoming'], 'balance' => $l['balance'], 'lb' => $l];
    }

    /** Annual leave still free to request: balance minus annual days already waiting for approval. */
    public static function available(int $id, int $y): float
    {
        $waiting = (float) self::value("SELECT COALESCE(SUM(days),0) FROM hr_leaves WHERE user_id=? AND type='annual' AND status='pending' AND YEAR(start_date)=?", [$id, $y]);

        return max(0.0, self::leaveYear($id, $y)['balance'] - $waiting);
    }

    /** Full 8-hour blocks in a number of hours. */
    public static function blocks(float $hours): int
    {
        return (int) floor($hours / 8 + 1e-9);
    }

    /** Leave days made from approved time off, newest first. The last ones of a year are non-pay once annual leave has run out. */
    public static function conversions(int $id): array
    {
        $byYear = [];
        foreach (self::rows("SELECT id,off_date,hours FROM hr_timeoffs WHERE user_id=? AND status='approved' ORDER BY off_date, start_time, id", [$id]) as $r) {
            $byYear[substr($r['off_date'], 0, 4)][] = $r;
        }
        $out = [];
        foreach ($byYear as $y => $list) {
            $run = 0.0;
            $dates = [];
            foreach ($list as $r) {
                $before = self::blocks($run);
                $run += (float) $r['hours'];
                for ($k = $before; $k < self::blocks($run); $k++) {
                    $dates[] = $r['off_date'];
                }
            }
            $paid = count($dates) - (int) round(self::leaveYear($id, (int) $y)['to']['unpaid']);
            foreach ($dates as $i => $d) {
                $out[] = ['date' => $d, 'type' => $i >= $paid ? 'nonpay' : 'annual'];
            }
        }
        usort($out, fn ($a, $b) => strcmp($b['date'], $a['date']));

        return array_slice($out, 0, 150);
    }

    // ---- Timesheets ------------------------------------------------------------------------------

    public static function options(): array
    {
        $o = array_fill_keys(self::OPTION_KINDS, []);
        foreach (self::rows('SELECT id,kind,label,ask_detail FROM hr_ts_options ORDER BY sort,id') as $r) {
            $o[$r['kind']][] = ['id' => (int) $r['id'], 'label' => $r['label'], 'ask' => (int) $r['ask_detail']];
        }

        return $o;
    }

    /** @return array<int, list<array>> timesheet id => its activities */
    public static function items(array $ids): array
    {
        $by = [];
        if ($ids) {
            foreach (DB::table('hr_timesheet_items')->whereIn('ts_id', $ids)->orderBy('id')->get() as $r) {
                $by[$r->ts_id][] = ['id' => (int) $r->id, 'activity' => $r->activity, 'location' => $r->loc, 'issue_no' => $r->issue_no, 'site' => $r->site,
                    'site_detail' => $r->site_detail, 'owner' => $r->owner_name, 'machine_id' => $r->machine_id, 'hours' => (float) $r->hours, 'description' => $r->description,
                    'review' => (bool) $r->needs_review];
            }
        }

        return $by;
    }

    /** Hours of time off asked for on a day (pending or approved). */
    public static function offHours(int $id, string $d): float
    {
        return (float) self::value("SELECT COALESCE(SUM(hours),0) FROM hr_timeoffs WHERE user_id=? AND off_date=? AND status IN ('pending','approved')", [$id, $d]);
    }

    /** The day's time off shown as activities. */
    public static function offItems(int $id, string $d): array
    {
        return array_map(fn ($r) => ['id' => 0, 'sys' => true, 'activity' => 'Time Off', 'hours' => (float) $r['hours'],
            'description' => 'Time off '.self::niceTime($r['start_time']).' to '.self::niceTime($r['end_time']).'. Added automatically.'],
            self::rows("SELECT start_time,end_time,hours FROM hr_timeoffs WHERE user_id=? AND off_date=? AND status IN ('pending','approved') ORDER BY start_time", [$id, $d]));
    }

    /** More than 3 days back: the person has to accept "late creation" to start that day's timesheet. */
    public static function isLate(string $d): bool
    {
        return strtotime(date('Y-m-d')) - strtotime($d) > 3 * 86400;
    }

    /** Leave asked for or approved on a day: no timesheet is needed. */
    public static function hasLeave(int $id, string $d): bool
    {
        return self::row("SELECT 1 FROM hr_leaves WHERE user_id=? AND status IN ('pending','approved') AND ? BETWEEN start_date AND end_date", [$id, $d]) !== null;
    }

    /** After an activity was removed: updates the day's hours, or drops the timesheet when nothing is left on it. */
    public static function tidySheet(int $ts): void
    {
        if (DB::table('hr_timesheet_items')->where('ts_id', $ts)->exists()) {
            self::recalc($ts);
        } else {
            DB::table('hr_timesheets')->where('id', $ts)->delete();
        }
    }

    /** A day's hours = its activities plus any time off that day, so a day with time off still adds up. */
    public static function recalc(int $ts): void
    {
        DB::update("UPDATE hr_timesheets t SET hours=(SELECT COALESCE(SUM(i.hours),0) FROM hr_timesheet_items i WHERE i.ts_id=t.id)
            + (SELECT COALESCE(SUM(o.hours),0) FROM hr_timeoffs o WHERE o.user_id=t.user_id AND o.off_date=t.work_date AND o.status IN ('pending','approved')) WHERE t.id=?", [$ts]);
    }

    // ---- Reject comments on timesheets (update-153) ------------------------------------------------
    // Kept per person and day, not on the timesheet: removing the last activity deletes the timesheet, and the comments must outlive that.

    /** The reject comments still open, oldest first. @return array<int, array<string, list<array{by: string, at: string, note: string}>>> person > day > comments */
    public static function rejects(array $people, string $from, string $to): array
    {
        $out = [];
        foreach (DB::table('hr_timesheet_rejects')->whereIn('user_id', $people)->whereBetween('work_date', [$from, $to])->whereNull('closed_at')->orderBy('id')->get() as $r) {
            $out[(int) $r->user_id][$r->work_date][] = ['by' => $r->rejected_by, 'at' => $r->rejected_at, 'note' => $r->note];
        }

        return $out;
    }

    public static function keepReject(int $id, string $d, string $by, string $note): void
    {
        if ($note !== '') {
            DB::table('hr_timesheet_rejects')->insert(['user_id' => $id, 'work_date' => $d, 'note' => $note, 'rejected_by' => $by, 'rejected_at' => now()]);
        }
    }

    /** The day was approved (or deleted by HR): its comments no longer show. */
    public static function closeRejects(int $id, string $d): void
    {
        DB::table('hr_timesheet_rejects')->where('user_id', $id)->where('work_date', $d)->whereNull('closed_at')->update(['closed_at' => now()]);
    }

    /** After time off changed: bring that day's timesheet total up to date, unless it is already approved. */
    public static function syncDay(int $id, string $d): void
    {
        if ($ts = self::value("SELECT id FROM hr_timesheets WHERE user_id=? AND work_date=? AND status<>'approved'", [$id, $d])) {
            self::recalc((int) $ts);
        }
    }

    // ---- Telling people --------------------------------------------------------------------------

    /** Tells one person on the bell list and by phone alert, following their own choices. Emails: App\Support\EmailNotices. */
    public static function tell(int $id, string $type, string $title, array $lines, string $url, int $by): void
    {
        $to = Staff::where('active', true)->find($id);
        if ($to && $id !== $by && Notify::wants($to, $type)) {
            Notify::sendTo([$to], $type, $title, implode(' ', $lines), $url);
        }
    }

    public static function mail(Staff $to, string $subject, array $lines, string $url): void
    {
        $body = EmailNotices::body('Hi '.$to->name, $lines, $url, true);
        Mail::raw($body, fn ($m) => $m->to($to->email)->subject(preg_replace('/\s+/', ' ', $subject)));
    }

    /** Who decides this person's requests: their supervisor, else (none set, or one who can no longer decide) the HR admins. @return list<int> */
    public static function approversOf(int $id): array
    {
        $sup = (int) self::value("SELECT s.id FROM hr_profiles p JOIN hr_people s ON s.id=p.supervisor_id WHERE p.staff_id=? AND s.id<>p.staff_id AND s.active=1 AND s.role<>'staff'", [$id]);
        if ($sup) {
            return [$sup];
        }

        return array_column(self::rows("SELECT id FROM hr_people WHERE role='admin' AND active=1 AND id<>?", [$id]), 'id');
    }

    /** $kind: leave, timeoff or timesheet. $masked replaces $line in emails to extra addresses, when $line says something private. */
    public static function tellApprovers(array $me, string $kind, string $title, string $line, ?string $masked = null): void
    {
        $approvers = array_map('intval', self::approversOf((int) $me['id']));
        foreach ($approvers as $id) {
            self::tell($id, 'hr_request', $title, [$line, 'It is waiting for your approval.'], route('hr.approvals'), (int) $me['id']);
        }
        try {
            EmailNotices::hrRequest($kind.'_request', $me, $approvers, $title, $line, $masked ?? $line);
        } catch (\Throwable $e) {
            Log::error('HR email failed: '.$e->getMessage()); // the request itself is saved
        }
    }
}
