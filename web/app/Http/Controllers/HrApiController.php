<?php

namespace App\Http\Controllers;

use App\Hr\AutoEntries;
use App\Hr\ClockFile;
use App\Hr\Hr;
use App\Hr\HrFiles;
use App\Models\Staff;
use App\Support\Access;
use App\Support\EmailNotices;
use App\Support\ServerFiles;
use App\Support\Team;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Data for the HR pages: /hr/api/{action}, answered as JSON for public/js/hr.js (update-64).
 * GET reads, POST changes. Rules and sums are in App\Hr\Hr. A rule that is not met ends the
 * request with {"error": "..."} (Hr::fail), which the page shows to the person.
 */
class HrApiController extends Controller
{
    /** action => [method, who may use it: account (Admin role or HR Admin Edit), staff, boss (supervisors and HR admins) or admin (HR Admin access level: GET needs View, POST needs Edit)] */
    private const ACTIONS = [
        'me' => ['GET', 'staff'], 'badge' => ['GET', 'staff'], 'today' => ['GET', 'staff'], 'req_list' => ['GET', 'staff'], 'leave_sched' => ['GET', 'staff'],
        'clash' => ['GET', 'staff'], 'week' => ['GET', 'staff'], 'sheets' => ['GET', 'staff'], 'att_status' => ['GET', 'staff'],
        'photo_set' => ['POST', 'staff'], 'photo_clear' => ['POST', 'staff'], 'leave_add' => ['POST', 'staff'], 'timeoff_add' => ['POST', 'staff'],
        'cancel' => ['POST', 'staff'], 'ts_item_save' => ['POST', 'staff'], 'ts_item_del' => ['POST', 'staff'], 'ts_submit' => ['POST', 'staff'],
        'ts_recall' => ['POST', 'staff'], 'ts_held' => ['POST', 'staff'], 'clock' => ['POST', 'staff'],
        'pending' => ['GET', 'boss'], 'decide' => ['POST', 'boss'],
        'summary' => ['GET', 'admin'], 'report' => ['GET', 'admin'], 'checklist' => ['GET', 'admin'], 'lock_list' => ['GET', 'admin'], 'audit_list' => ['GET', 'admin'],
        'users_list' => ['GET', 'admin'], 'leave_get' => ['GET', 'admin'], 'wt_get' => ['GET', 'admin'], 'opt_list' => ['GET', 'admin'],
        'lock_set' => ['POST', 'admin'], 'admin_ts_set' => ['POST', 'admin'], 'admin_req_status' => ['POST', 'admin'], 
        'accounts_list' => ['GET', 'account'], 'user_save' => ['POST', 'account'], 'user_password' => ['POST', 'account'], 'user_remove' => ['POST', 'account'],
        'leave_set' => ['POST', 'admin'], 'wt_set' => ['POST', 'admin'], 'mail_test' => ['POST', 'admin'], 'opt_save' => ['POST', 'admin'],
        'opt_del' => ['POST', 'admin'], 'opt_move' => ['POST', 'admin'], 'hol_add' => ['POST', 'admin'], 'hol_del' => ['POST', 'admin'],
    ];

    /** GET action => the HR Admin tabs that use it. People with View need one of these tabs; none = Edit only (Settings page). */
    private const ADMIN_READS = ['users_list' => ['staff', 'sum', 'mail'], 'leave_get' => ['staff', 'sum'], 'wt_get' => [], 'opt_list' => [], 'summary' => ['sum'],
        'report' => ['rep'], 'checklist' => ['end'], 'lock_list' => ['end'], 'audit_list' => ['audit']];

    private const TABLES = ['ts' => 'hr_timesheets', 'lv' => 'hr_leaves', 'to' => 'hr_timeoffs'];

    private const DATES = ['ts' => 'work_date', 'lv' => 'start_date', 'to' => 'off_date'];

    /** How many weeks the leave schedule can show; the first is the default. */
    private const SCHED_WEEKS = [4, 8, 12];

    private const DAY_NAMES = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    private Request $request;

    /** The signed-in person's row from hr_people. */
    private array $me;

    private int $uid;

    private string $today;

    public function handle(Request $request, string $action)
    {
        [$method, $who] = self::ACTIONS[$action] ?? abort(404);
        abort_unless($request->isMethod($method), 405);
        $this->request = $request;
        $user = $request->user();
        if ($who === 'account') {
            if (! $user->isAdmin() && ! Hr::isAdmin($user)) {
                Hr::fail('You do not have access to this part of HR Admin.', 403);
            }
            Hr::syncPeople();
        }
        // Admins manage accounts even when they are not in HR themselves.
        $this->me = Hr::person($user) ?? ($who === 'account' ? Hr::row('SELECT * FROM hr_people WHERE id=?', [$user->id]) : null) ?? Hr::fail('You are not set up in HR. Ask your HR admin.', 403);
        $this->uid = (int) $this->me['id'];
        $this->today = date('Y-m-d');
        if ($who === 'admin' && $this->me['role'] !== 'admin' && ! array_intersect(self::ADMIN_READS[$action] ?? [], Hr::adminTabs($this->me))) {
            Hr::fail($method === 'POST' && Hr::adminTabs($this->me) ? 'You can view HR Admin, but not change it.' : 'You do not have access to this part of HR Admin.', 403);
        }
        if ($who === 'boss' && $this->me['role'] === 'staff') {
            Hr::fail('Supervisors only.', 403);
        }
        if (str_starts_with($action, 'ts_') && ! Hr::needsTimesheet($this->me)) {
            Hr::fail('You do not need to submit timesheets. Ask your HR admin if this should change.', 403);
        }
        Hr::flush();

        return response()->json($this->{str_replace('_', '', ucwords('do_'.$action, '_'))}())->header('Cache-Control', 'no-store');
    }

    // ---- Reading the input -----------------------------------------------------------------------

    private function text(string $k): string
    {
        $v = $this->request->input($k);

        return is_scalar($v) ? trim((string) $v) : '';
    }

    private function need(string $k): string
    {
        $v = $this->text($k);

        return $v !== '' ? $v : Hr::fail('Please fill in '.str_replace('_', ' ', $k).'.');
    }

    private function checkDay(string $v, string $k): string
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            Hr::fail(ucfirst(str_replace('_', ' ', $k)).' is not a valid date.');
        }

        return $v;
    }

    private function day(string $k): string
    {
        return $this->checkDay($this->need($k), $k);
    }

    private static function isTime(string $v): bool
    {
        return (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v);
    }

    private function time(string $k): string
    {
        $v = $this->need($k);

        return self::isTime($v) ? $v : Hr::fail(ucfirst(str_replace('_', ' ', $k)).' is not a valid time.');
    }

    private function id(string $k = 'id'): int
    {
        return (int) $this->need($k);
    }

    /** @return array{int, int} year and month from ?y= and ?m= */
    private function yearMonth(): array
    {
        $y = (int) ($this->text('y') ?: date('Y'));
        $m = (int) ($this->text('m') ?: date('n'));

        return [$y >= 2000 && $y <= 2100 ? $y : (int) date('Y'), $m >= 1 && $m <= 12 ? $m : (int) date('n')];
    }

    private function ym(string $default): string
    {
        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $this->text('ym')) ? $this->text('ym') : $default;
    }

    /** @return array{string, string} first and last day of a "2026-12" month */
    private static function monthRange(string $ym): array
    {
        return ["$ym-01", date('Y-m-t', strtotime("$ym-01"))];
    }

    private static function plus(string $d, int $days): string
    {
        return date('Y-m-d', strtotime("$d ".sprintf('%+d', $days).' day'));
    }

    /** Name of a person HR knows, or stop. */
    private function who(int $id): string
    {
        return Hr::value('SELECT name FROM hr_people WHERE id=?', [$id]) ?? Hr::fail('Unknown staff member.');
    }

    /** Each row's "photo" reference becomes a link (needs "pid", the person's id, which is dropped). */
    private static function photos(array $rows): array
    {
        return array_map(function ($r) {
            $r['photo'] = self::photoUrl($r['photo'], (int) $r['pid']);
            unset($r['pid']);

            return $r;
        }, $rows);
    }

    private static function photoUrl(?string $ref, int $id): ?string
    {
        return $ref ? route('hr.photo', ['staff' => $id, 'v' => substr(md5($ref), 0, 8)]) : null;
    }

    /** Saves with a lock on the person's profile, so two taps at once cannot pass the same check twice. */
    private function once(int $person, Closure $work): mixed
    {
        return DB::transaction(function () use ($person, $work) {
            DB::table('hr_profiles')->where('staff_id', $person)->lockForUpdate()->first();

            return $work();
        });
    }

    // ---- Own account and dashboard ---------------------------------------------------------------

    private function doMe(): array
    {
        $types = [];
        foreach (Hr::workTypes() as $code => $label) {
            $types[] = ['code' => $code, 'label' => $label];
        }

        return ['id' => $this->uid, 'name' => $this->me['name'], 'full_name' => $this->me['full_name'], 'email' => $this->me['email'], 'emp_no' => $this->me['emp_no'],
            'role' => $this->me['role'], 'admin_tabs' => Hr::adminTabs($this->me), 'photo' => self::photoUrl($this->me['photo'], $this->uid), 'types' => $types,
            'wt' => Hr::workTime($this->me['work_type']), 'holidays' => Hr::holidays(), 'approvals' => Hr::approvals($this->me)];
    }

    private function doBadge(): array
    {
        return ['approvals' => Hr::approvals($this->me)];
    }

    private function doPhotoSet(): array
    {
        HrFiles::setProfilePhoto($this->uid, $this->text('photo'));

        return ['ok' => true];
    }

    private function doPhotoClear(): array
    {
        HrFiles::setProfilePhoto($this->uid, null);

        return ['ok' => true];
    }

    /** Who has leave on a day: approved first, then still waiting for approval (update-156). */
    private function away(string $d): array
    {
        $rows = Hr::rows("SELECT u.id AS pid,u.name,u.photo,r.type,r.status FROM hr_leaves r JOIN hr_people u ON u.id=r.user_id
            WHERE (r.status='approved' OR (r.status='pending' AND u.active=1)) AND ? BETWEEN r.start_date AND r.end_date ORDER BY r.status='pending', u.name", [$d]);

        return self::photos($this->maskTypes($rows));
    }

    /** Hides sensitive leave types of other people from everyone but HR admins. */
    private function maskTypes(array $rows): array
    {
        return array_map(function ($r) {
            if ($this->me['role'] !== 'admin' && (int) $r['pid'] !== $this->uid) {
                $r['type'] = Hr::maskType($r['type']);
            }

            return $r;
        }, $rows);
    }

    private function doToday(): array
    {
        $y = (int) date('Y');
        $count = fn (string $sql, array $more = []) => (int) Hr::value("SELECT COUNT(*) FROM $sql", [$this->uid, ...$more]);

        $sheets = Hr::needsTimesheet($this->me); // otherwise nothing about timesheets needs attention

        // Work days this week, up to today, with no hours sent, that are not a holiday or approved leave.
        $mon = date('Y-m-d', strtotime('monday this week'));
        $work = explode(',', Hr::workTime($this->me['work_type'])['workdays']);
        $hol = Hr::holidayMap();
        $have = array_column(Hr::rows("SELECT work_date FROM hr_timesheets WHERE user_id=? AND status<>'draft' AND work_date BETWEEN ? AND ?", [$this->uid, $mon, $this->today]), 'work_date', 'work_date');
        $leave = Hr::rows("SELECT start_date,end_date FROM hr_leaves WHERE user_id=? AND status='approved' AND start_date<=? AND end_date>=?", [$this->uid, $this->today, $mon]);
        $missing = 0;
        for ($d = $mon; $d <= $this->today; $d = self::plus($d, 1)) {
            $onLeave = array_filter($leave, fn ($l) => $l['start_date'] <= $d && $l['end_date'] >= $d);
            if (in_array(date('N', strtotime($d)), $work, true) && ! isset($hol[$d]) && ! isset($have[$d]) && ! $onLeave) {
                $missing++;
            }
        }

        return Hr::balance($this->uid, $y) + [
            'year' => $y,
            'open' => Hr::row('SELECT in_at FROM hr_attendance WHERE user_id=? AND out_at IS NULL ORDER BY id DESC LIMIT 1', [$this->uid]),
            'pending' => [
                'leave' => $count("hr_leaves WHERE user_id=? AND status='pending'"),
                'off' => $count("hr_timeoffs WHERE user_id=? AND status='pending'"),
                'rejected' => ! $sheets ? 0 : $count("hr_timesheets WHERE user_id=? AND status='rejected' AND work_date>=?", [self::plus($this->today, -31)]),
            ],
            'missing_days' => $sheets ? $missing : 0,
            // Activities added from service work: not reviewed yet on days still open, and waiting for a day to take them.
            'review' => ! $sheets ? ['n' => 0, 'd' => null] : Hr::row("SELECT COUNT(*) AS n, MIN(t.work_date) AS d FROM hr_timesheet_items i JOIN hr_timesheets t ON t.id=i.ts_id
                WHERE t.user_id=? AND i.needs_review=1 AND t.status IN ('draft','rejected')", [$this->uid]),
            'held' => ! $sheets ? ['n' => 0, 'd' => null] : Hr::row('SELECT COUNT(*) AS n, MIN(work_date) AS d FROM hr_auto_entries WHERE user_id=? AND held=1 AND work_date<=?', [$this->uid, $this->today]),
            'approvals' => Hr::approvals($this->me),
            'today' => $this->away($this->today), 'tomorrow' => $this->away(self::plus($this->today, 1)),
            'medical' => Hr::leaveDays($this->uid, "type IN ('medical','hospitalization')", "$y-01-01", $this->today),
            'other_leave' => Hr::leaveDays($this->uid, "type NOT IN ('annual','medical','hospitalization')", "$y-01-01", $this->today),
        ];
    }

    // ---- Leave and time off ----------------------------------------------------------------------

    private function doReqList(): array
    {
        $y = (int) date('Y');
        $leaves = Hr::rows('SELECT id,type,start_date,end_date,days,remarks,attachment,status,decision_note FROM hr_leaves WHERE user_id=? ORDER BY start_date DESC LIMIT 150', [$this->uid]);

        return [
            'lv' => self::attachments($leaves),
            'to' => Hr::rows('SELECT id,off_date,start_time,end_time,hours,remarks,status,decision_note FROM hr_timeoffs WHERE user_id=? ORDER BY off_date DESC, start_time DESC LIMIT 150', [$this->uid]),
            'avail' => Hr::available($this->uid, $y),
            'tocv' => Hr::leaveYear($this->uid, $y)['to'],
            'conv' => Hr::conversions($this->uid),
        ];
    }

    /** Leave of person $id with links to the attachments (medical certificates), which only HR admins, their supervisor and they themselves may open. */
    private function ownAttachments(int $id, array $leaves): array
    {
        $may = $id === $this->uid || ($this->me['role'] !== 'staff' && Hr::row('SELECT 1 FROM hr_people u WHERE u.id=? AND '.Hr::scope($this->me), [$id]));

        return self::attachments($may ? $leaves : array_map(fn ($r) => ['attachment' => null] + $r, $leaves));
    }

    private static function attachments(array $leaves): array
    {
        return array_map(fn ($r) => ['attachment' => $r['attachment'] ? route('hr.attachment', $r['id']) : null] + $r, $leaves);
    }

    /** Leave schedule: everyone in HR with their leave and time off, from the Monday of ?from= for ?weeks= weeks. Sensitive leave types of others show as 'other'. */
    private function doLeaveSched(): array
    {
        $from = $this->text('from') !== '' ? $this->day('from') : $this->today;
        $from = date('Y-m-d', strtotime('monday this week', strtotime($from)));
        $weeks = in_array((int) $this->text('weeks'), self::SCHED_WEEKS, true) ? (int) $this->text('weeks') : self::SCHED_WEEKS[0];
        $to = self::plus($from, $weeks * 7 - 1);
        $lv = Hr::rows("SELECT u.id AS pid,x.type,x.start_date,x.end_date,x.days+0 AS days,x.status FROM hr_leaves x JOIN hr_people u ON u.id=x.user_id
            WHERE u.active=1 AND x.status IN ('approved','pending') AND x.start_date<=? AND x.end_date>=? ORDER BY x.start_date", [$to, $from]);
        $people = Hr::rows('SELECT id,id AS pid,name,photo FROM hr_people WHERE active=1 ORDER BY name');

        return ['from' => $from, 'to' => $to, 'weeks' => $weeks, 'people' => self::photos($people), 'lv' => $this->maskTypes($lv),
            'off' => Hr::rows("SELECT u.id AS pid,x.off_date,x.start_time,x.end_time,x.status FROM hr_timeoffs x JOIN hr_people u ON u.id=x.user_id
                WHERE u.active=1 AND x.status IN ('approved','pending') AND x.off_date BETWEEN ? AND ? ORDER BY x.off_date, x.start_time", [$from, $to]),
            'hol' => Hr::rows('SELECT hdate,name FROM hr_holidays WHERE hdate BETWEEN ? AND ? ORDER BY hdate', [$from, $to])];
    }

    /** Others away on these dates, own team first. */
    private function doClash(): array
    {
        return Hr::rows("SELECT u.name,r.status,COALESCE(u.supervisor_id=?,0) AS same_team FROM hr_leaves r JOIN hr_people u ON u.id=r.user_id
            WHERE r.user_id<>? AND r.status IN ('pending','approved') AND r.start_date<=? AND r.end_date>=? ORDER BY same_team DESC, u.name LIMIT 12",
            [$this->me['supervisor_id'], $this->uid, $this->day('end'), $this->day('start')]);
    }

    private function doLeaveAdd(): array
    {
        $type = $this->need('type');
        if (! isset(Hr::LEAVE_LABEL[$type])) {
            Hr::fail('Choose a leave type.');
        }
        $s = $this->day('start_date');
        $e = $this->day('end_date');
        if ($e < $s) {
            Hr::fail('End date is before the start date.');
        }
        $days = (float) $this->need('days');
        if ($days <= 0 || $days > round((strtotime($e) - strtotime($s)) / 86400) + 1) {
            Hr::fail('No of days does not fit the dates you picked.');
        }
        $id = $this->once($this->uid, function () use ($type, $s, $e, $days) {
            if (Hr::row("SELECT 1 FROM hr_leaves WHERE user_id=? AND status IN ('pending','approved') AND start_date<=? AND end_date>=?", [$this->uid, $e, $s])) {
                Hr::fail('You already have leave on these dates.', 409);
            }
            if ($type === 'annual' && Hr::available($this->uid, (int) substr($s, 0, 4)) <= 0) {
                Hr::fail('You have no annual leave balance left for that year. Choose another leave type, such as non-pay leave.');
            }
            $file = $this->request->file('attachment');

            return DB::table('hr_leaves')->insertGetId(['user_id' => $this->uid, 'type' => $type, 'start_date' => $s, 'end_date' => $e, 'days' => $days,
                'remarks' => mb_substr($this->text('remarks'), 0, 255), 'address' => mb_substr($this->text('address'), 0, 255),
                'attachment' => $file ? HrFiles::saveAttachment($file) : null]);
        });
        if ($this->request->hasFile('attachment')) {
            ServerFiles::trySend('leave', $id); // after the request is saved, so a slow Google cannot lose it
        }
        $when = Hr::niceDate($s).($e !== $s ? ' to '.Hr::niceDate($e) : '').' ('.Hr::num($days).' day'.($days == 1 ? '' : 's').').';
        $asked = fn (string $what) => $this->me['name'].' has requested '.$what.': '.$when;
        Hr::tellApprovers($this->me, 'leave', 'Leave request from '.$this->me['name'], $asked(Hr::LEAVE_LABEL[$type].' leave'),
            $asked(Hr::maskType($type) === 'other' ? 'leave' : Hr::LEAVE_LABEL[$type].' leave'));

        return ['ok' => true];
    }

    private function doTimeoffAdd(): array
    {
        $d = $this->day('off_date');
        $s = $this->time('start_time');
        $e = $this->time('end_time');
        $h = round((strtotime("$d $e") - strtotime("$d $s")) / 3600, 2);
        if ($h <= 0 || $h > 8) {
            Hr::fail('Time off must be more than 0 and at most 8 hours, and end after it starts.');
        }
        $this->once($this->uid, function () use ($d, $s, $e, $h) {
            if (Hr::row("SELECT 1 FROM hr_timeoffs WHERE user_id=? AND off_date=? AND status IN ('pending','approved') AND start_time<? AND end_time>?", [$this->uid, $d, $e, $s])) {
                Hr::fail('You already have time off that overlaps these hours.', 409);
            }
            // Every full 8 hours of time off in a year turns into a day of leave: the person confirms when this request does that.
            $y = (int) substr($d, 0, 4);
            $sum = fn (string $st) => (float) Hr::value('SELECT COALESCE(SUM(hours),0) FROM hr_timeoffs WHERE user_id=? AND status=? AND off_date BETWEEN ? AND ?', [$this->uid, $st, "$y-01-01", "$y-12-31"]);
            $approved = $sum('approved');
            $so = $approved + $sum('pending');
            $days = Hr::blocks($so + $h) - Hr::blocks($so);
            if ($days > 0 && ! $this->request->boolean('confirm')) {
                $left = max(0.0, Hr::leaveYear($this->uid, $y)['balance'] - (Hr::blocks($so) - Hr::blocks($approved)));
                $paid = min((float) $days, $left);
                Hr::fail('Please confirm this time off.', 409, ['needs_confirm' => true, 'accumulated' => $so, 'request' => $h, 'days' => $days,
                    'new_counter' => fmod($so + $h, 8.0), 'balance_before' => $left, 'balance_after' => $left - $paid, 'unpaid' => $days - $paid]);
            }
            DB::table('hr_timeoffs')->insert(['user_id' => $this->uid, 'off_date' => $d, 'start_time' => $s, 'end_time' => $e, 'hours' => $h,
                'remarks' => mb_substr($this->text('remarks'), 0, 255)]);
            Hr::syncDay($this->uid, $d);
        });
        Hr::tellApprovers($this->me, 'timeoff', 'Time off request from '.$this->me['name'], $this->me['name'].' has requested time off on '.Hr::niceDate($d).', '
            .Hr::niceTime($s).' to '.Hr::niceTime($e).' ('.Hr::num($h).' h).');

        return ['ok' => true];
    }

    /** Own pending item, or an approved one until its last day has passed. */
    private function doCancel(): array
    {
        $k = $this->need('kind');
        if (! in_array($k, ['lv', 'to'], true)) {
            Hr::fail('Invalid request.');
        }
        [$table, $date, $end] = [self::TABLES[$k], self::DATES[$k], $k === 'lv' ? 'end_date' : 'off_date'];
        $r = Hr::row("SELECT id,status,$date AS d,$end AS e FROM $table WHERE id=? AND user_id=?", [$this->id(), $this->uid]);
        if (! $r || ! in_array($r['status'], ['pending', 'approved'], true)) {
            Hr::fail('This item cannot be cancelled.', 409);
        }
        if ($r['status'] === 'approved' && $r['e'] < $this->today) {
            Hr::fail('Ask HR to change an approved item that is already in the past.', 409);
        }
        DB::table($table)->where('id', $r['id'])->update(['status' => 'cancelled']);
        if ($k === 'to') {
            Hr::syncDay($this->uid, $r['d']);
        }

        return ['ok' => true];
    }

    // ---- Timesheet: activities per day, one submission per day -------------------------------------

    /** The person's own timesheet days of a month, newest first, with days not sent yet. */
    private function doSheets(): array
    {
        [$y, $m] = $this->yearMonth();
        [$s, $e] = self::monthRange(sprintf('%04d-%02d', $y, $m));
        $rows = Hr::rows('SELECT id,work_date,hours,status FROM hr_timesheets WHERE user_id=? AND work_date BETWEEN ? AND ? ORDER BY work_date DESC', [$this->uid, $s, $e]);
        $items = Hr::items(array_column($rows, 'id'));

        $rec = ClockFile::days([$this->uid], $s, $e)[$this->uid] ?? [];

        return ['needed' => Hr::needsTimesheet($this->me),
            'rows' => array_map(fn ($r) => $r + ['rec' => $rec[$r['work_date']] ?? null, 'items' => array_merge($items[$r['id']] ?? [], Hr::offItems($this->uid, $r['work_date']))], $rows)];
    }

    private function doWeek(): array
    {
        $mon = date('Y-m-d', strtotime('monday this week', strtotime($this->checkDay($this->text('start') ?: $this->today, 'start'))));
        $end = self::plus($mon, 6);
        $w = Hr::workTime($this->me['work_type']);
        $hol = Hr::holidayMap();
        $sheets = array_column(Hr::rows('SELECT id,work_date,hours,status,decision_note,late_on FROM hr_timesheets WHERE user_id=? AND work_date BETWEEN ? AND ?', [$this->uid, $mon, $end]), null, 'work_date');
        $items = Hr::items(array_column($sheets, 'id'));
        $leaves = Hr::rows("SELECT type,start_date,end_date,status FROM hr_leaves WHERE user_id=? AND status IN ('pending','approved') AND start_date<=? AND end_date>=? ORDER BY status='approved' DESC", [$this->uid, $end, $mon]);
        $offs = Hr::rows("SELECT off_date,start_time,end_time,hours,status FROM hr_timeoffs WHERE user_id=? AND status IN ('pending','approved') AND off_date BETWEEN ? AND ? ORDER BY start_time", [$this->uid, $mon, $end]);
        $clock = [];
        foreach (Hr::rows('SELECT DATE(in_at) AS d, MIN(in_at) AS i, MAX(out_at) AS o FROM hr_attendance WHERE user_id=? AND in_at>=? AND in_at<? AND out_at IS NOT NULL GROUP BY DATE(in_at)', [$this->uid, $mon, self::plus($end, 1)]) as $r) {
            $clock[$r['d']] = ['in' => substr($r['i'], 11, 5), 'out' => substr($r['o'], 11, 5)];
        }
        $needed = Hr::needsTimesheet($this->me);
        $held = $needed ? AutoEntries::held($this->uid, $mon, $end) : [];
        $rec = ClockFile::days([$this->uid], $mon, $end)[$this->uid] ?? [];
        $rejects = Hr::rejects([$this->uid], $mon, $end)[$this->uid] ?? [];
        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $d = self::plus($mon, $i);
            $leave = array_values(array_filter($leaves, fn ($l) => $l['start_date'] <= $d && $l['end_date'] >= $d))[0] ?? null;
            $off = array_values(array_map(fn ($o) => ['start_time' => substr($o['start_time'], 0, 5), 'end_time' => substr($o['end_time'], 0, 5), 'hours' => (float) $o['hours'], 'status' => $o['status']],
                array_filter($offs, fn ($o) => $o['off_date'] === $d)));
            $r = $sheets[$d] ?? null;
            $its = $r ? $items[$r['id']] ?? [] : [];
            $total = array_sum(array_column($its, 'hours')) + array_sum(array_column($off, 'hours'));
            [$n, $x15, $x2] = Hr::split($d, $total, $w, $hol);
            $days[] = ['date' => $d, 'workday' => (bool) ($w['days'][$i + 1]['work'] ?? 0), 'holiday' => $hol[$d] ?? null,
                'leave' => $leave ? ['type' => $leave['type'], 'status' => $leave['status']] : null, 'off' => $off, 'sched' => $w['days'][$i + 1] ?? null,
                'calc' => ['hours' => $total, 'n' => $n, 'x15' => $x15, 'x2' => $x2],
                'ts' => $r ? ['status' => $r['status'], 'decision_note' => $r['decision_note'], 'late' => ! empty($r['late_on']), 'items' => $its] : null,
                'rejects' => $rejects[$d] ?? [], 'held' => $held[$d] ?? [], 'clock' => $clock[$d] ?? null, 'rec' => $rec[$d] ?? null, 'locked' => Hr::locked($d), 'future' => $d > $this->today];
        }
        $late = fn (string $from, string $to) => (int) Hr::value('SELECT COUNT(*) FROM hr_timesheets WHERE user_id=? AND late_on BETWEEN ? AND ?', [$this->uid, $from, $to]);

        return ['start' => $mon, 'end' => $end, 'days' => $days, 'needed' => $needed, 'rec_to' => ClockFile::lastDate(), 'opts' => Hr::options(),
            'units' => DB::table('machines')->where('hidden', false)->where('ownership', 'own_fleet')->whereNull('deleted_at')->orderBy('unit_id')->pluck('unit_id')->unique()->values()->all(),
            'late' => ['month' => $late(date('Y-m-01'), date('Y-m-t')), 'year' => $late(date('Y-01-01'), date('Y-12-31'))]];
    }

    /** The person's timesheet for a day they may still change, or null when there is none yet. */
    private function openSheet(string $d): ?array
    {
        if ($d > $this->today) {
            Hr::fail('You cannot add hours for a future day.');
        }
        if (Hr::locked($d)) {
            Hr::fail('That month is locked. Ask HR.', 423);
        }
        if (Hr::hasLeave($this->uid, $d)) {
            Hr::fail('You have leave applied on this day, so no timesheet is needed. Cancel the leave first if you worked.', 409);
        }
        $h = Hr::row('SELECT id,status FROM hr_timesheets WHERE user_id=? AND work_date=?', [$this->uid, $d]);
        if ($h && $h['status'] === 'approved') {
            Hr::fail('This day is already approved. Ask HR to change it.', 409);
        }
        if ($h && $h['status'] === 'pending') {
            Hr::fail('This day was sent for approval. Use Recall to make changes.', 409);
        }

        return $h;
    }

    /** Starts a day's timesheet; days more than 3 days back need the person to accept "late creation". */
    private function newSheet(string $d): int
    {
        if (Hr::isLate($d) && ! $this->request->boolean('late')) {
            Hr::fail('This day is more than 3 days ago. Choose Late creation first.', 422, ['needs_late' => true]);
        }

        return DB::table('hr_timesheets')->insertGetId(['user_id' => $this->uid, 'work_date' => $d, 'status' => 'draft', 'late_on' => Hr::isLate($d) ? $this->today : null]);
    }

    /** Checks one activity from the form. A choice since removed from the lists stays valid on an activity that already has it. */
    private function activity(?object $old = null): array
    {
        $opts = Hr::options();
        $picked = [];
        $ask = false;
        foreach (['activity' => 'activity', 'site' => 'site', 'owner' => 'owner_name'] as $k => $col) {
            $v = $this->text($k);
            if ($v === '') {
                Hr::fail("Please choose the $k.");
            }
            $opt = array_values(array_filter($opts[$k], fn ($o) => $o['label'] === $v))[0] ?? null;
            if (! $opt && $old?->$col !== $v) {
                Hr::fail("\"$v\" is not an available $k. Reload the page and choose again.");
            }
            if ($k === 'site') {
                $ask = (bool) ($opt['ask'] ?? false);
            }
            $picked[$col] = $v;
        }
        $loc = $this->text('location');
        if ($loc !== '' && ! in_array($loc, ['in_house', 'on_site'], true)) {
            Hr::fail('Choose In-House or On Site.');
        }
        if ($ask && $this->text('site_detail') === '') {
            Hr::fail('Please specify the site.');
        }
        $machine = $this->need('machine_id');
        $about = $this->need('description');
        $h = round((float) $this->text('hours'), 2);
        if ($h <= 0 || $h > 24) {
            Hr::fail('Hours spent must be more than 0 and at most 24.');
        }

        return $picked + ['loc' => $loc ?: null, 'issue_no' => mb_substr($this->text('issue_no'), 0, 60), 'site_detail' => mb_substr($this->text('site_detail'), 0, 120),
            'machine_id' => mb_substr($machine, 0, 80), 'hours' => $h, 'description' => mb_substr($about, 0, 500)];
    }

    /** Saves an activity on a timesheet and updates the day's total. */
    private function putActivity(int $person, string $d, int $sheet, array $row, int $id = 0): void
    {
        $others = (float) DB::table('hr_timesheet_items')->where('ts_id', $sheet)->where('id', '<>', $id)->sum('hours');
        if ($others + $row['hours'] + Hr::offHours($person, $d) > 24) {
            Hr::fail('A day cannot have more than 24 hours in total.');
        }
        if ($id) {
            DB::table('hr_timesheet_items')->where('id', $id)->update($row + ['needs_review' => false]);
        } else {
            DB::table('hr_timesheet_items')->insert($row + ['ts_id' => $sheet]);
        }
        Hr::recalc($sheet);
    }

    private function doTsItemSave(): array
    {
        $d = $this->day('date');
        $id = (int) $this->text('id');
        $this->once($this->uid, function () use ($d, $id) {
            $h = $this->openSheet($d);
            $old = $id && $h ? DB::table('hr_timesheet_items')->where('id', $id)->where('ts_id', $h['id'])->first() : null;
            if ($id && ! $old) {
                Hr::fail('That activity no longer exists.', 404);
            }
            $row = $this->activity($old);
            $this->putActivity($this->uid, $d, $h ? (int) $h['id'] : $this->newSheet($d), $row, $id);
        });

        return ['ok' => true];
    }

    private function doTsItemDel(): array
    {
        $r = Hr::row('SELECT i.id,i.ts_id,t.work_date FROM hr_timesheet_items i JOIN hr_timesheets t ON t.id=i.ts_id WHERE i.id=? AND t.user_id=?', [$this->id(), $this->uid])
            ?? Hr::fail('That activity no longer exists.', 404);
        $this->openSheet($r['work_date']);
        DB::table('hr_timesheet_items')->where('id', $r['id'])->delete();
        Hr::tidySheet((int) $r['ts_id']);

        return ['ok' => true];
    }

    private function doTsSubmit(): array
    {
        $d = $this->day('date');
        $hours = $this->once($this->uid, function () use ($d) {
            $h = $this->openSheet($d);
            $has = $h && DB::table('hr_timesheet_items')->where('ts_id', $h['id'])->exists();
            if (! $has && Hr::offHours($this->uid, $d) <= 0) {
                Hr::fail('Add at least one activity before sending the day.');
            }
            $id = $h ? (int) $h['id'] : $this->newSheet($d);
            Hr::recalc($id);
            DB::table('hr_timesheets')->where('id', $id)->update(['status' => 'pending', 'decision_note' => null, 'approver_id' => null, 'decided_at' => null]);

            return (float) DB::table('hr_timesheets')->where('id', $id)->value('hours');
        });
        Hr::tellApprovers($this->me, 'timesheet', 'Timesheet from '.$this->me['name'], $this->me['name'].' has submitted the timesheet for '.Hr::niceDate($d).' ('.Hr::num($hours).' h).');

        return ['ok' => true];
    }

    private function doTsRecall(): array
    {
        $d = $this->day('date');
        if (Hr::locked($d)) {
            Hr::fail('That month is locked. Ask HR.', 423);
        }
        if (! DB::table('hr_timesheets')->where('user_id', $this->uid)->where('work_date', $d)->where('status', 'pending')->update(['status' => 'draft'])) {
            Hr::fail('Only a day that is waiting for approval can be recalled.', 409);
        }
        // Service work finished after the day was sent goes on now (not on a day with leave: that one cannot be edited).
        if (! Hr::hasLeave($this->uid, $d)) {
            $this->once($this->uid, fn () => AutoEntries::release($this->uid, $d, (int) DB::table('hr_timesheets')->where('user_id', $this->uid)->where('work_date', $d)->value('id')));
        }

        return ['ok' => true];
    }

    /** Activities from service work the day could not take at the time: add them now, or "Not needed". */
    private function doTsHeld(): array
    {
        $d = $this->day('date');
        if ($this->need('do') === 'drop') {
            AutoEntries::dismiss($this->uid, $d);

            return ['ok' => true];
        }
        $this->once($this->uid, function () use ($d) {
            $h = $this->openSheet($d);
            if (! AutoEntries::heldRows($this->uid)->where('work_date', $d)->exists()) {
                Hr::fail('Nothing is waiting for this day any more. Reload the page.', 409);
            }
            if (! AutoEntries::release($this->uid, $d, $h ? (int) $h['id'] : $this->newSheet($d))) {
                Hr::fail('A day cannot have more than 24 hours in total.');
            }
        });

        return ['ok' => true];
    }

    // ---- Attendance ------------------------------------------------------------------------------

    private function doAttStatus(): array
    {
        $from = date('Y-m-01 00:00:00');
        $selfies = fn (array $rows) => array_map(fn ($r) => ['in_photo' => route('hr.selfie', [$r['id'], 'in']), 'out_photo' => $r['out_photo'] ? route('hr.selfie', [$r['id'], 'out']) : null] + $r, $rows);
        $team = $this->me['role'] === 'staff' ? [] : Hr::rows('SELECT u.id AS pid,u.name,u.photo,a.id,a.in_at,a.out_at,a.out_photo FROM hr_attendance a JOIN hr_people u ON u.id=a.user_id
            WHERE a.in_at>=? AND u.id<>? AND '.Hr::scope($this->me).' ORDER BY u.name, a.in_at DESC', [$from, $this->uid]);

        return [
            'open' => Hr::row('SELECT id,in_at FROM hr_attendance WHERE user_id=? AND out_at IS NULL ORDER BY id DESC LIMIT 1', [$this->uid]),
            'last' => Hr::value('SELECT MAX(out_at) FROM hr_attendance WHERE user_id=?', [$this->uid]),
            'mine' => $selfies(Hr::rows('SELECT id,in_at,out_at,out_photo FROM hr_attendance WHERE user_id=? AND in_at>=? ORDER BY in_at DESC', [$this->uid, $from])),
            'team' => $selfies(self::photos($team)),
        ];
    }

    private function doClock(): array
    {
        $in = $this->need('dir') === 'in';
        $check = function () use ($in): ?int {
            $open = DB::table('hr_attendance')->where('user_id', $this->uid)->whereNull('out_at')->orderByDesc('id')->value('id');
            if ($in && $open) {
                Hr::fail('You are already clocked in.', 409);
            }
            if (! $in && ! $open) {
                Hr::fail('You are not clocked in.', 409);
            }

            return $open;
        };
        $now = now();
        $check();
        $photo = HrFiles::saveJpeg($this->text('photo'), 'attendance');
        $this->once($this->uid, function () use ($check, $in, $now, $photo) {
            $open = $check();
            if ($in) {
                DB::table('hr_attendance')->insert(['user_id' => $this->uid, 'in_at' => $now, 'in_photo' => $photo]);
            } else {
                DB::table('hr_attendance')->where('id', $open)->update(['out_at' => $now, 'out_photo' => $photo]);
            }
        });

        return ['ok' => true];
    }

    // ---- Approvals (supervisors and HR admins) ----------------------------------------------------

    /** The person's own team. HR admins can ask for everyone's (all=1), for example when a supervisor is away. */
    private function doPending(): array
    {
        $scope = $this->request->boolean('all') ? Hr::scope($this->me) : Hr::ownTeam($this->me);
        $list = fn (string $table, string $cols, string $order) => Hr::rows("SELECT u.id AS pid,u.name,u.photo,x.user_id,$cols FROM $table x JOIN hr_people u ON u.id=x.user_id
            WHERE x.status='pending' AND u.id<>? AND $scope ORDER BY $order", [$this->uid]);

        $leaves = $list('hr_leaves', 'x.id,u.supervisor_id AS sup,x.type,x.start_date,x.end_date,x.days,x.remarks,x.attachment', 'x.start_date');
        foreach ($leaves as &$r) {
            $r['balance'] = $r['type'] === 'annual' ? Hr::leaveYear((int) $r['user_id'], (int) substr($r['start_date'], 0, 4))['balance'] : null;
            $r['away'] = $r['sup'] ? array_column(Hr::rows("SELECT DISTINCT u.name FROM hr_leaves x JOIN hr_people u ON u.id=x.user_id
                WHERE x.status='approved' AND x.user_id<>? AND u.supervisor_id=? AND x.start_date<=? AND x.end_date>=? LIMIT 6", [$r['user_id'], $r['sup'], $r['end_date'], $r['start_date']]), 'name') : [];
        }
        unset($r);

        $sheets = $list('hr_timesheets', 'x.id,x.work_date,x.hours,u.work_type', 'x.work_date DESC, u.name');
        $items = Hr::items(array_column($sheets, 'id'));
        $hol = Hr::holidayMap();
        $times = [];
        $dates = array_column($sheets, 'work_date');
        $rec = $sheets ? ClockFile::days(array_column($sheets, 'user_id'), min($dates), max($dates)) : [];
        $rejects = $sheets ? Hr::rejects(array_column($sheets, 'user_id'), min($dates), max($dates)) : [];
        foreach ($sheets as &$r) {
            $d = $r['work_date'];
            $r['rec'] = $rec[$r['user_id']][$d] ?? null;
            $r['rejects'] = $rejects[$r['user_id']][$d] ?? [];
            $w = $times[$r['work_type']] ??= Hr::workTime($r['work_type']);
            $r['items'] = array_merge($items[$r['id']] ?? [], Hr::offItems((int) $r['user_id'], $d));
            [$r['n'], $r['x15'], $r['x2']] = Hr::split($d, (float) $r['hours'], $w, $hol);
            $r['holiday'] = $hol[$d] ?? null;
            $r['normal'] = isset($hol[$d]) ? 0.0 : (float) ($w['days'][(int) date('N', strtotime($d))]['normal_hours'] ?? 0);
            $r['short'] = $r['normal'] > 0 && (float) $r['hours'] < $r['normal'];
        }
        unset($r);

        return ['mine' => Hr::approvals($this->me), 'rec_to' => ClockFile::lastDate(), 'ts' => self::photos($sheets), 'lv' => self::photos(self::attachments($leaves)),
            'to' => self::photos($list('hr_timeoffs', 'x.id,x.off_date,x.start_time,x.end_time,x.hours,x.remarks', 'x.off_date'))];
    }

    /** Approves or rejects one item. */
    private function doDecide(): array
    {
        [$k, $id, $dec, $note] = [$this->need('kind'), $this->id(), $this->need('decision'), mb_substr($this->text('note'), 0, 255)];
        if (! isset(self::TABLES[$k]) || ! in_array($dec, ['approved', 'rejected'], true)) {
            Hr::fail('Invalid request.');
        }
        $date = self::DATES[$k];
        $r = Hr::row('SELECT x.*,u.name,u.supervisor_id AS sup,u.needs_timesheet FROM '.self::TABLES[$k].' x JOIN hr_people u ON u.id=x.user_id WHERE x.id=?', [$id]);
        if (! $r) {
            Hr::fail('That item no longer exists.', 404);
        }
        if ((int) $r['user_id'] === $this->uid || ($this->me['role'] !== 'admin' && (int) $r['sup'] !== $this->uid)) {
            Hr::fail($r['name'].' is not in your team.', 403);
        }
        if ($k === 'ts' && Hr::locked($r[$date])) {
            Hr::fail('That month is locked. Ask HR.', 423);
        }
        $done = DB::transaction(function () use ($k, $id, $dec, $note, $r, $date) {
            $done = DB::table(self::TABLES[$k])->where('id', $id)->where('status', 'pending')
                ->update(['status' => $dec, 'approver_id' => $this->uid, 'decision_note' => $note, 'decided_at' => now()]);
            if ($done && $k === 'ts') {
                $dec === 'approved' ? Hr::closeRejects((int) $r['user_id'], $r[$date]) : Hr::keepReject((int) $r['user_id'], $r[$date], $this->me['name'], $note);
            }

            return $done;
        });
        if (! $done) {
            Hr::fail('This was already decided or changed. Reload the list.', 409);
        }
        if ($k === 'to') {
            Hr::syncDay((int) $r['user_id'], $r[$date]);
        }

        $when = Hr::niceDate($r[$date]);
        [$what, $detail, $page] = match ($k) {
            'lv' => ['Leave request', $when.($r['end_date'] !== $r['start_date'] ? ' to '.Hr::niceDate($r['end_date']) : ''), 'hr.leave'],
            'to' => ['Time off request', $when.', '.Hr::niceTime($r['start_time']).' to '.Hr::niceTime($r['end_time']), 'hr.timeoff'],
            'ts' => ['Timesheet', $when, 'hr.timesheet'],
        };
        $lines = ['Your '.lcfirst($what)." ($detail) has been $dec by ".$this->me['name'].'.'];
        if ($dec === 'rejected' && $note !== '') {
            $lines[] = 'Reason: '.$note;
        }
        if ($dec === 'rejected' && $k === 'ts' && Hr::needsTimesheet($r)) {
            $lines[] = 'Please fix it and send the day again.';
        }
        $url = route($page, $k === 'ts' ? ['d' => $r[$date]] : []);
        Hr::tell((int) $r['user_id'], 'hr_decision', "$what $dec", $lines, $url, $this->uid);
        try {
            $kind = ['lv' => 'leave', 'to' => 'timeoff', 'ts' => 'timesheet'][$k].'_decision';
            EmailNotices::hrDecision($kind, Staff::findOrFail($r['user_id']), "$what $dec", $lines, $url,
                $what.' of '.$r['name']." ($detail) has been $dec by ".$this->me['name'].'.');
        } catch (\Throwable $e) {
            report($e); // the decision itself is saved
        }

        return ['ok' => true];
    }

    // ---- HR admin: summary, report, month end ------------------------------------------------------

    private function doSummary(): array
    {
        $t = $this->id('user_id');
        [$y, $m] = $this->yearMonth();
        $c = Hr::month($t, $y, $m);
        [$s, $e] = self::monthRange(sprintf('%04d-%02d', $y, $m));
        $ps = date('Y-m-01', strtotime("$s -1 month"));
        $items = Hr::items(array_column($c['rows'], 'id'));
        $rec = ClockFile::days([$t], $s, $e)[$t] ?? [];
        $rejects = Hr::rejects([$t], $s, $e)[$t] ?? [];
        $medical = "type IN ('medical','hospitalization')";
        $other = "type NOT IN ('annual','medical','hospitalization')";
        $upTo = min($this->today, "$y-12-31");
        $prev = date('Y-m', strtotime($ps));
        $conv = Hr::conversions($t); // leave made from time off
        $convIn = fn (string $ym) => array_values(array_filter($conv, fn ($c) => str_starts_with($c['date'], $ym)));

        return Hr::balance($t, $y) + [
            'rows' => array_map(fn ($r) => $r + ['rec' => $rec[$r['work_date']] ?? null, 'rejects' => $rejects[$r['work_date']] ?? [], 'items' => $items[$r['id']] ?? []], $c['rows']), 't' => $c['t'],
            'lv' => $this->ownAttachments($t, Hr::rows('SELECT id,type,start_date,end_date,days,status,remarks,attachment FROM hr_leaves WHERE user_id=? AND start_date<=? AND end_date>=? ORDER BY start_date', [$t, $e, $s])),
            'to' => Hr::rows('SELECT id,off_date,start_time,end_time,hours,status,remarks FROM hr_timeoffs WHERE user_id=? AND off_date BETWEEN ? AND ? ORDER BY off_date', [$t, $s, $e]),
            'conv' => $convIn(substr($s, 0, 7)), 'conv_prev' => count($convIn($prev)), 'locked' => Hr::locked($s),
            'this_month' => Hr::leaveDays($t, '1=1', $s, $e), 'prev_month' => Hr::leaveDays($t, '1=1', $ps, date('Y-m-t', strtotime($ps))), 'prev_label' => date('F Y', strtotime($ps)),
            'medical_ytd' => Hr::leaveDays($t, $medical, "$y-01-01", $upTo), 'other_ytd' => Hr::leaveDays($t, $other, "$y-01-01", $upTo),
            'medical_month' => Hr::leaveDays($t, $medical, $s, $e), 'other_month' => Hr::leaveDays($t, $other, $s, $e),
        ];
    }

    /** Everyone who submits timesheets, and anyone else who has some in the month. */
    private function doReport(): array
    {
        [$y, $m] = $this->yearMonth();
        [$s, $e] = self::monthRange(sprintf('%04d-%02d', $y, $m));

        return array_map(fn ($u) => $u + Hr::month((int) $u['id'], $y, $m)['t'], Hr::rows("SELECT u.id,u.name,u.emp_no,u.work_type FROM hr_people u
            WHERE u.active=1 AND (u.needs_timesheet=1 OR EXISTS (SELECT 1 FROM hr_timesheets t WHERE t.user_id=u.id AND t.status<>'draft' AND t.work_date BETWEEN ? AND ?))
            ORDER BY u.name", [$s, $e]));
    }

    private function doChecklist(): array
    {
        $ym = $this->ym(date('Y-m', strtotime('first day of last month')));
        [$s, $e] = self::monthRange($ym);

        return ['ym' => $ym, 'locked' => Hr::locked($s),
            'pending_ts' => (int) Hr::value("SELECT COUNT(*) FROM hr_timesheets WHERE status='pending' AND work_date BETWEEN ? AND ?", [$s, $e]),
            'pending_lv' => (int) Hr::value("SELECT COUNT(*) FROM hr_leaves WHERE status='pending' AND start_date<=? AND end_date>=?", [$e, $s]),
            'pending_to' => (int) Hr::value("SELECT COUNT(*) FROM hr_timeoffs WHERE status='pending' AND off_date BETWEEN ? AND ?", [$s, $e]),
            'missing' => array_column(Hr::rows("SELECT u.name FROM hr_people u WHERE u.active=1 AND u.needs_timesheet=1 AND NOT EXISTS
                (SELECT 1 FROM hr_timesheets t WHERE t.user_id=u.id AND t.status<>'draft' AND t.work_date BETWEEN ? AND ?) ORDER BY u.name", [$s, $e]), 'name'),
            'exempt' => array_column(Hr::rows('SELECT name FROM hr_people WHERE active=1 AND needs_timesheet=0 ORDER BY name'), 'name')];
    }

    private function doLockList(): array
    {
        return Hr::rows('SELECT l.ym,l.locked_at,u.name AS by_name FROM hr_month_locks l LEFT JOIN hr_people u ON u.id=l.locked_by ORDER BY l.ym DESC LIMIT 24');
    }

    private function doLockSet(): array
    {
        $ym = $this->ym('') ?: Hr::fail('Invalid month.');
        $lock = $this->request->boolean('lock');
        if ($lock) {
            DB::table('hr_month_locks')->insertOrIgnore(['ym' => $ym, 'locked_by' => $this->uid, 'locked_at' => now()]);
        } else {
            DB::table('hr_month_locks')->where('ym', $ym)->delete();
        }
        Hr::audit($this->uid, $lock ? 'month_locked' : 'month_unlocked', 'month', null, $ym);

        return ['ok' => true];
    }

    private function doAuditList(): array
    {
        return Hr::rows('SELECT a.at,a.action,a.detail,u.name AS actor FROM hr_audit_log a LEFT JOIN hr_people u ON u.id=a.actor_id ORDER BY a.id DESC LIMIT 150');
    }

    // ---- HR admin: changing records (all logged) ---------------------------------------------------

    private function doAdminTsSet(): array
    {
        $t = $this->id('user_id');
        $d = $this->day('work_date');
        $who = $this->who($t);
        if (Hr::locked($d)) {
            Hr::fail('That month is locked. Unlock it in Month-end first.', 423);
        }
        if ($this->request->boolean('delete')) {
            DB::table('hr_timesheets')->where('user_id', $t)->where('work_date', $d)->delete();
            Hr::closeRejects($t, $d);
            Hr::audit($this->uid, 'timesheet_deleted', 'timesheet', $t, "$who $d");

            return ['ok' => true];
        }
        $status = $this->need('status');
        if (! in_array($status, ['pending', 'approved', 'rejected'], true)) {
            Hr::fail('Check the status.');
        }
        $row = $this->text('activity') !== '' ? $this->activity() : null;
        $this->once($t, function () use ($t, $d, $who, $status, $row) {
            $id = (int) DB::table('hr_timesheets')->where('user_id', $t)->where('work_date', $d)->value('id');
            if (! $id && ! $row) {
                Hr::fail('Add at least one activity for a new day.');
            }
            $id = $id ?: DB::table('hr_timesheets')->insertGetId(['user_id' => $t, 'work_date' => $d, 'status' => $status]);
            if ($row) {
                $this->putActivity($t, $d, $id, $row);
            }
            Hr::recalc($id);
            DB::table('hr_timesheets')->where('id', $id)->update(['status' => $status, 'decision_note' => 'Edited by HR'] + $this->decided($status));
            if ($status === 'approved') {
                Hr::closeRejects($t, $d);
            }
            $hours = Hr::num((float) DB::table('hr_timesheets')->where('id', $id)->value('hours'));
            Hr::audit($this->uid, 'timesheet_edited', 'timesheet', $t, "$who $d now {$hours}h, $status".($row ? ", added {$row['activity']} {$row['hours']}h" : ''));
        });

        return ['ok' => true];
    }

    private function decided(string $status): array
    {
        return $status === 'pending' ? ['approver_id' => null, 'decided_at' => null] : ['approver_id' => $this->uid, 'decided_at' => now()];
    }

    private function doAdminReqStatus(): array
    {
        [$k, $id, $status] = [$this->need('kind'), $this->id(), $this->need('status')];
        if (! in_array($k, ['lv', 'to'], true) || ! in_array($status, ['pending', 'approved', 'rejected', 'cancelled'], true)) {
            Hr::fail('Invalid request.');
        }
        $table = self::TABLES[$k];
        $r = Hr::row("SELECT x.user_id,x.status,x.".self::DATES[$k]." AS d,u.name FROM $table x JOIN hr_people u ON u.id=x.user_id WHERE x.id=?", [$id]) ?? Hr::fail('Item not found.', 404);
        if (Hr::locked($r['d'])) {
            Hr::fail('That month is locked. Unlock it in Month-end first.', 423);
        }
        DB::table($table)->where('id', $id)->update(['status' => $status, 'decision_note' => 'Changed by HR'] + $this->decided($status));
        if ($k === 'to') {
            Hr::syncDay((int) $r['user_id'], $r['d']);
        }
        Hr::audit($this->uid, 'request_status', $k === 'lv' ? 'leave' : 'timeoff', $id, "{$r['name']} {$r['d']}: {$r['status']} to $status");

        return ['ok' => true];
    }

    // ---- HR admin: people --------------------------------------------------------------------------

    private function doUsersList(): array
    {
        Hr::syncPeople();
        if (! in_array('staff', Hr::adminTabs($this->me), true)) { // only the name list of Monthly summary, not the Staff tab's details
            return Hr::rows('SELECT id,name,needs_timesheet,active FROM hr_people WHERE active=1 ORDER BY name');
        }

        $rows = self::photos(Hr::rows('SELECT u.id,u.id AS pid,u.emp_no,u.full_name,u.name,u.photo,u.email,u.role,p.role AS base_role,u.hr_admin,u.work_type,u.supervisor_id,u.join_date,u.active,u.in_hr,u.needs_timesheet,u.can_sign_in,s.name AS supervisor
            FROM hr_people u JOIN hr_profiles p ON p.staff_id=u.id LEFT JOIN hr_people s ON s.id=u.supervisor_id ORDER BY u.name'));
        if (! $this->request->user()->isAdmin()) {
            return $rows;
        }

        return $this->withAccounts($rows);
    }

    /** The staff list for admins without HR Admin Edit: accounts and access, no HR details. */
    private function doAccountsList(): array
    {
        if (! $this->request->user()->isAdmin()) {
            Hr::fail('Admins only.', 403);
        }

        return $this->withAccounts(Hr::rows('SELECT id,full_name,full_name AS name,email,hr_admin,in_hr,can_sign_in,can_sign_in AS active FROM hr_people ORDER BY full_name'));
    }

    /** Adds what admins set in the staff form: the account and the access level (update-82). */
    private function withAccounts(array $rows): array
    {
        $staff = Staff::all()->keyBy('id');
        $own = DB::table('staff_access')->whereIn('module', array_keys(Access::roleModules()))->get()->groupBy('staff_id');
        $defaults = Access::roleDefaults();

        return array_map(function ($r) use ($staff, $own, $defaults) {
            $s = $staff[$r['id']];
            $set = isset($own[$r['id']]) ? $own[$r['id']]->pluck('level', 'module')->all() : [];

            return $r + ['has_password' => (bool) $s->password, 'temp_password' => $s->must_change_password, 'last_login' => $s->last_login_at?->format('Y-m-d H:i:s'),
                'last_active' => $s->last_active_at?->format('Y-m-d H:i:s'), 'online' => $s->active && (bool) $s->online_until?->isFuture(),
                'phone' => $s->phone, 'app_role' => $s->role, 'custom' => $set !== [], 'levels' => $set + $defaults[$s->role]];
        }, $rows);
    }

    /**
     * Saves the staff form (id 0 = a new person). HR admins set the HR details. Name, email, phone, sign-in and access
     * level are only taken from Admins, because they decide who can open what (update-82).
     */
    private function doUserSave(): array
    {
        $new = ! $this->id();
        $hr = Hr::isAdmin($this->request->user());
        $account = $new || ! $hr || $this->request->has('email') || $this->request->has('app_role');
        if ($account && ! $this->request->user()->isAdmin()) {
            Hr::fail('Only admins can add people or change their account and access level.', 403);
        }
        try {
            $id = DB::transaction(function () use ($new, $account, $hr) { // all of it is saved, or nothing
                $id = $account ? $this->saveAccount($new) : $this->id();
                if ($hr) {
                    $this->saveHrDetails($id, $new);
                } else {
                    Hr::audit($this->uid, $new ? 'staff_added' : 'staff_updated', 'staff', $id, $this->who($id).', account and access');
                }

                return $id;
            });
        } catch (ValidationException $e) {
            Hr::fail($e->validator->errors()->first());
        }

        return ['ok' => true, 'id' => $id];
    }

    /** Name, email, phone, sign-in and access level. Access is 'default' (follows the role) or 'custom' (own level per module). */
    private function saveAccount(bool $new): int
    {
        $by = $this->request->user();
        $role = $this->need('app_role');
        $levels = $this->request->input('m');
        $levels = is_array($levels) ? $levels : [];
        $custom = $this->text('access') === 'custom';
        foreach (array_keys(Access::MODULES) as $m) {
            if (isset($levels[$m]) ? ! is_string($levels[$m]) || ! isset(Access::LEVELS[$levels[$m]]) : $custom && ! in_array($m, Access::BY_HAND, true)) {
                Hr::fail('Choose a level for '.Access::MODULES[$m]['name'].'.');
            }
        }
        if (! isset(Access::ROLES[$role])) {
            Hr::fail('Choose a role from the list.');
        }
        $staff = $new ? null : (Staff::find($this->id()) ?? Hr::fail('This person no longer exists.', 404));
        $data = Team::account($this->request->only('name', 'email', 'phone'), $staff) + ['active' => $this->request->boolean('active')];
        if ($staff?->is($by) && ! $data['active']) {
            Hr::fail('You cannot set yourself to inactive. Ask another admin.');
        }
        if ($staff) {
            Team::update($staff, $data);
        } else {
            $staff = Staff::forceCreate($data + ['role' => $role]);
            Hr::syncPeople();
        }
        if ($problem = Team::setAccess($by, $staff, $role, $custom ? $levels : array_intersect_key($levels, array_flip(Access::BY_HAND)))) {
            Hr::fail($problem);
        }

        return (int) $staff->id;
    }

    /** The staff member an admin is changing the account of. */
    private function accountOf(): Staff
    {
        if (! $this->request->user()->isAdmin()) {
            Hr::fail('Only admins can do this.', 403);
        }

        return Staff::find($this->id()) ?? Hr::fail('This person no longer exists.', 404);
    }

    private function doUserPassword(): array
    {
        $staff = $this->accountOf();
        if ($staff->is($this->request->user())) {
            Hr::fail('Change your own password from Profile > Change password.');
        }
        $temporary = Team::temporaryPassword($staff);
        Hr::audit($this->uid, 'password_reset', 'staff', $staff->id, $staff->name);

        return ['password' => $temporary];
    }

    private function doUserRemove(): array
    {
        $staff = $this->accountOf();
        if ($problem = Team::remove($this->request->user(), $staff)) {
            Hr::fail($problem, 409);
        }
        Hr::audit($this->uid, 'staff_removed', 'staff', $staff->id, "{$staff->name}, {$staff->email}");

        return ['ok' => true];
    }

    private function saveHrDetails(int $id, bool $new): void
    {
        $this->who($id);
        // An HR Admin page opened before update-79 does not send this one: keep what is set.
        $sheets = $this->request->has('needs_timesheet') ? $this->request->boolean('needs_timesheet') : (bool) Hr::value('SELECT needs_timesheet FROM hr_profiles WHERE staff_id=?', [$id]);
        [$role, $work, $short, $join, $sup, $in] = [$this->need('role'), $this->need('work_type'), $this->need('short_name'), $this->text('join_date'), (int) $this->text('supervisor_id'), $this->request->boolean('in_hr')];
        // HR admin is an access level now (update-81). A page opened before that may still send it: keep what is set.
        $role = $role === 'admin' ? (string) Hr::value('SELECT role FROM hr_profiles WHERE staff_id=?', [$id]) : $role;
        if (! in_array($role, ['staff', 'supervisor'], true) || ! isset(Hr::workTypes()[$work])) {
            Hr::fail('Invalid role or work type.');
        }
        if (mb_strlen($short) > 30) {
            Hr::fail('Short name can be up to 30 characters.');
        }
        if ($join !== '') {
            $this->checkDay($join, 'join_date');
        }
        if ($id === $this->uid && ! $in) {
            Hr::fail('You cannot take yourself out of HR.');
        }
        if ($sup && ($sup === $id || ! Hr::row("SELECT 1 FROM hr_people WHERE id=? AND role<>'staff'", [$sup]))) {
            Hr::fail('Choose a supervisor or admin as the supervisor.');
        }
        if ($role === 'staff' && ($n = DB::table('hr_profiles')->where('supervisor_id', $id)->count())) {
            Hr::fail("$n staff report to this person. Give them another supervisor first, or keep the supervisor role.", 409);
        }
        if ($sup) { // stays their supervisor if their HR Admin access is taken away later
            DB::table('hr_profiles')->where('staff_id', $sup)->update(['role' => 'supervisor']);
        }
        if ($sup && $sup !== (int) Hr::value('SELECT supervisor_id FROM hr_profiles WHERE staff_id=?', [$id])) { // kept in step on the account
            DB::table('staff')->where('id', $id)->update(['supervisor' => DB::table('staff')->where('id', $sup)->value('name')]);
        }
        DB::table('hr_profiles')->where('staff_id', $id)->update(['emp_no' => mb_substr($this->text('emp_no'), 0, 30), 'short_name' => $short, 'role' => $role,
            'work_type' => $work, 'supervisor_id' => $sup ?: null, 'join_date' => $join ?: null, 'in_hr' => $in, 'needs_timesheet' => $sheets]);
        Hr::audit($this->uid, $new ? 'staff_added' : 'staff_updated', 'staff', $id, "$short, $role, $work".($join ? ", joined $join" : '').($in ? '' : ', not in HR').($sheets ? '' : ', no timesheets'));
    }

    /** @return int a sensible year from ?y= / year */
    private function year(string $k): int
    {
        $y = (int) ($this->text($k) ?: date('Y'));

        return $y >= 2000 && $y <= 2100 ? $y : Hr::fail('Choose a valid year.');
    }

    private function doLeaveGet(): array
    {
        $t = $this->id('user_id');

        return ['name' => $this->who($t)] + Hr::leaveYear($t, $this->year('y'));
    }

    private function doLeaveSet(): array
    {
        $t = $this->id('user_id');
        $y = $this->year('year');
        $who = $this->who($t);
        $v = [];
        foreach (['entitled', 'accumulated', 'prev'] as $k) {
            $x = $this->text($k);
            if ($x !== '' && (! is_numeric($x) || (float) $x < 0 || (float) $x > 400)) {
                Hr::fail("Check the $k days: use a number from 0 to 400, or leave it empty for automatic.");
            }
            $v[$k] = $x === '' ? null : round((float) $x, 1);
        }
        $note = mb_substr($this->text('note'), 0, 200);
        if (array_filter($v, fn ($x) => $x !== null)) {
            DB::table('hr_leave_years')->updateOrInsert(['user_id' => $t, 'year' => $y], $v + ['note' => $note, 'updated_by' => $this->uid, 'updated_at' => now()]);
        } else {
            DB::table('hr_leave_years')->where('user_id', $t)->where('year', $y)->delete();
        }
        $f = fn ($x) => $x ?? 'auto';
        Hr::audit($this->uid, 'leave_adjusted', 'leave', $t, "$who $y: entitled {$f($v['entitled'])}, accumulated {$f($v['accumulated'])}, previous year {$f($v['prev'])}".($note !== '' ? " ($note)" : ''));

        return ['ok' => true];
    }

    // ---- HR admin: work times, holidays, activity lists, email -------------------------------------

    private function doWtGet(): array
    {
        return ['types' => array_map(fn ($c) => Hr::workTime((string) $c), array_keys(Hr::workTypes())), 'holidays' => Hr::holidays()];
    }

    /** Saves all work times at once; ones left out are removed if nobody uses them. */
    private function doWtSet(): array
    {
        $list = $this->request->input('types');
        if (! is_array($list) || ! $list) {
            Hr::fail('Keep at least one work time.');
        }
        $existing = Hr::workTypes();
        $used = array_map('strval', array_keys($existing));
        $keep = [];
        $rows = [];
        foreach (array_values($list) as $sort => $t) {
            $label = trim((string) ($t['label'] ?? ''));
            $code = (string) ($t['code'] ?? '');
            if ($label === '' || mb_strlen($label) > 60) {
                Hr::fail('Give every work time a name (up to 60 characters).');
            }
            if (in_array(mb_strtolower($label), array_map(fn ($k) => mb_strtolower($k['label']), $keep), true)) {
                Hr::fail("Two work times are both named \"$label\".");
            }
            if (! isset($existing[$code])) {
                $base = substr(trim(preg_replace('/[^a-z0-9]+/', '_', strtolower($label)), '_'), 0, 24) ?: 'type';
                $code = $base;
                for ($i = 2; in_array($code, $used, true); $i++) {
                    $code = $base.'_'.$i;
                }
                $used[] = $code;
            }
            $keep[$code] = ['code' => $code, 'label' => $label, 'sort' => $sort + 1];
            $any = false;
            foreach (self::DAY_NAMES as $i => $name) {
                $d = $t['days'][$i + 1] ?? [];
                $on = filter_var($d['work'] ?? false, FILTER_VALIDATE_BOOLEAN);
                [$s, $e, $break, $h] = [(string) ($d['start_time'] ?? ''), (string) ($d['end_time'] ?? ''), (int) ($d['break_min'] ?? 0), 0];
                $ok = self::isTime($s) && self::isTime($e);
                if ($on && ! $ok) {
                    Hr::fail("Check the start and end time for $label on $name.");
                }
                if ($on) {
                    $h = round((strtotime("2000-01-01 $e") - strtotime("2000-01-01 $s")) / 3600 - $break / 60, 2);
                    if ($break < 0 || $break > 480 || $h <= 0) {
                        Hr::fail("Check the times and break for $label on $name: the day must have more than 0 normal hours.");
                    }
                    $any = true;
                } elseif (! $ok) {
                    [$s, $e] = ['08:00', '17:00'];
                }
                $rows[] = ['work_type' => $code, 'dow' => $i + 1, 'is_work' => $on, 'start_time' => $s, 'end_time' => $e, 'break_min' => max(0, min(480, $break)), 'normal_hours' => $h];
            }
            if (! $any) {
                Hr::fail("Pick at least one work day for $label.");
            }
        }
        $gone = array_diff_key($existing, $keep);
        foreach ($gone as $code => $label) {
            if ($n = DB::table('hr_profiles')->where('work_type', $code)->count()) {
                Hr::fail("\"$label\" is still assigned to $n staff. Move them to another work time in Staff first.", 409);
            }
        }
        DB::transaction(function () use ($keep, $rows, $gone) {
            DB::table('hr_worktypes')->upsert(array_values($keep), ['code'], ['label', 'sort']);
            DB::table('hr_worktypes')->whereIn('code', array_keys($gone))->delete();
            DB::table('hr_worktime_days')->whereIn('work_type', array_keys($gone))->delete();
            DB::table('hr_worktime_days')->upsert($rows, ['work_type', 'dow'], ['is_work', 'start_time', 'end_time', 'break_min', 'normal_hours']);
        });
        Hr::audit($this->uid, 'worktime_changed', 'settings', null, 'Work times saved: '.implode(', ', array_column($keep, 'label')));

        return ['ok' => true];
    }

    private function doHolAdd(): array
    {
        $d = $this->day('hdate');
        $name = mb_substr($this->need('name'), 0, 120);
        DB::table('hr_holidays')->updateOrInsert(['hdate' => $d], ['name' => $name]);
        Hr::audit($this->uid, 'holiday_added', 'holiday', null, "$d $name");

        return ['ok' => true];
    }

    private function doHolDel(): array
    {
        $d = $this->day('hdate');
        DB::table('hr_holidays')->where('hdate', $d)->delete();
        Hr::audit($this->uid, 'holiday_removed', 'holiday', null, $d);

        return ['ok' => true];
    }

    private function doOptList(): array
    {
        return Hr::options();
    }

    private function doOptSave(): array
    {
        [$k, $label, $id] = [$this->need('kind'), $this->need('label'), (int) $this->text('id')];
        if (! in_array($k, Hr::OPTION_KINDS, true) || mb_strlen($label) > 80) {
            Hr::fail('Use a name of up to 80 characters.');
        }
        $t = fn () => DB::table('hr_ts_options')->where('kind', $k);
        if ($t()->where('label', $label)->where('id', '<>', $id)->exists()) {
            Hr::fail("\"$label\" is already in this list.", 409);
        }
        $row = ['label' => $label, 'ask_detail' => $k === 'site' && $this->request->boolean('ask')];
        if (! $id) {
            $t()->insert($row + ['kind' => $k, 'sort' => (int) $t()->max('sort') + 1]);
        } elseif ($t()->where('id', $id)->exists()) {
            $t()->where('id', $id)->update($row);
        } else {
            Hr::fail('That item no longer exists.', 404);
        }
        Hr::audit($this->uid, 'option_saved', 'option', $id ?: null, "$k: $label");

        return ['ok' => true];
    }

    private function option(): object
    {
        return DB::table('hr_ts_options')->find($this->id()) ?? Hr::fail('That item no longer exists.', 404);
    }

    private function doOptDel(): array
    {
        $o = $this->option();
        if (DB::table('hr_ts_options')->where('kind', $o->kind)->count() < 2) {
            Hr::fail('Keep at least one item in each list.', 409);
        }
        DB::table('hr_ts_options')->where('id', $o->id)->delete();
        Hr::audit($this->uid, 'option_removed', 'option', $o->id, "{$o->kind}: {$o->label}");

        return ['ok' => true];
    }

    private function doOptMove(): array
    {
        $o = $this->option();
        $ids = DB::table('hr_ts_options')->where('kind', $o->kind)->orderBy('sort')->orderBy('id')->pluck('id')->all();
        $i = array_search($o->id, $ids);
        $j = $i + ((int) $this->text('dir') < 0 ? -1 : 1);
        if (isset($ids[$j])) {
            [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
            foreach ($ids as $n => $x) {
                DB::table('hr_ts_options')->where('id', $x)->update(['sort' => $n + 1]);
            }
        }

        return ['ok' => true];
    }

    /** A test email to yourself, or to whoever would decide a staff member's requests. */
    private function doMailTest(): array
    {
        $staff = (int) $this->text('staff_id');
        $ids = $staff ? Hr::approversOf($staff) : [$this->uid];
        $for = $staff ? $this->who($staff) : null;
        $sent = [];
        $error = null;
        foreach (Staff::whereIn('id', $ids)->where('active', true)->get() as $to) {
            try {
                Hr::mail($to, $for ? "HR test: notification for $for" : 'HR test email', [$for ? "This is a test of the approval notification for $for." : 'If you can read this, HR emails can reach you.'], route('hr'));
                $sent[] = $to->name.' <'.$to->email.'>';
            } catch (\Throwable $e) {
                report($e);
                $error = $e->getMessage();
            }
        }

        return ['sent_to' => $sent, 'error' => $error,
            'why' => $staff && ! Hr::value('SELECT supervisor_id FROM hr_profiles WHERE staff_id=?', [$staff]) ? 'No supervisor set, so the HR admins are told instead.' : ''];
    }
}
