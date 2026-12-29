<?php

namespace Tests\Feature;

use App\Hr\Hr;
use App\Models\Staff;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class HrTest extends TestCase
{
    use DatabaseTransactions;

    private Staff $worker;

    private Staff $boss;

    private Staff $hr;

    private Staff $other;

    protected function setUp(): void
    {
        parent::setUp();
        Hr::flush();
        $this->boss = $this->person('Boss', 'supervisor');
        $this->hr = $this->person('Hana HR', 'admin');
        $this->worker = $this->person('Wan Worker', 'staff', $this->boss->id);
        $this->other = $this->person('Other', 'staff');
    }

    private function person(string $name, string $hrRole, ?int $sup = null, string $role = 'service'): Staff
    {
        $s = Staff::forceCreate(['name' => $name, 'email' => uniqid().'@equip-inc.com', 'role' => $role, 'active' => true]);
        if ($hrRole === 'admin') {
            $this->level($s, 'edit');
        }
        DB::table('hr_profiles')->insert(['staff_id' => $s->id, 'role' => $hrRole === 'admin' ? 'staff' : $hrRole, 'work_type' => 'office', 'supervisor_id' => $sup, 'join_date' => '2018-01-01']);

        return $s->fresh();
    }

    /** Sets the HR Admin access level. */
    private function level(Staff $s, string $level): void
    {
        DB::table('staff_access')->updateOrInsert(['staff_id' => $s->id, 'module' => 'hr_admin'], ['level' => $level]);
    }

    private function read(Staff $as, string $action, array $q = [])
    {
        return $this->actingAs($as)->getJson(route('hr.api', ['action' => $action] + $q));
    }

    private function send(Staff $as, string $action, array $data = [])
    {
        return $this->actingAs($as)->postJson(route('hr.api', $action), $data);
    }

    private function workday(): string
    {
        // A past weekday within the last 3 days (or today), and not a holiday.
        $d = date('Y-m-d');
        while (date('N', strtotime($d)) > 5) {
            $d = date('Y-m-d', strtotime("$d -1 day"));
        }
        DB::table('hr_holidays')->where('hdate', $d)->delete();

        return $d;
    }

    private function activity(string $d, float $h): array
    {
        return ['date' => $d, 'activity' => 'Misc', 'site' => 'iParc', 'owner' => 'Own', 'machine_id' => 'EB22', 'hours' => $h, 'description' => 'Work', 'location' => 'in_house'];
    }

    public function test_menu_bottom_bar_and_pages(): void
    {
        $this->actingAs($this->worker)->get('/')->assertOk()->assertSee(route('hr'), false);
        $this->get('/hr')->assertOk()->assertSeeInOrder(['aria-label="HR"', 'Leave</a>', 'Time Off</a>', 'Dashboard</a>', 'Timesheet</a>', 'Attendance</a>'], false)
            ->assertSee('<a href="'.route('home').'" aria-label="Back"', false);
        foreach (['leave', 'time-off', 'timesheet', 'attendance'] as $p) {
            $this->get("/hr/$p")->assertOk()->assertSee('<a href="'.route('hr').'" aria-label="Back"', false);
        }
        $this->get('/hr/approvals')->assertForbidden();
        $this->get('/hr/admin')->assertForbidden();
        $this->actingAs($this->boss)->get('/hr/approvals')->assertOk();
        $this->get('/hr/admin')->assertForbidden();
        $this->actingAs($this->hr)->get('/hr/admin')->assertOk();
    }

    public function test_people_outside_hr_and_rental_admins(): void
    {
        $outside = Staff::forceCreate(['name' => 'Client', 'email' => uniqid().'@x.com', 'role' => 'view_only', 'active' => true]);
        $this->actingAs($outside)->get('/')->assertOk()->assertDontSee(route('hr').'"', false);
        $this->get('/services')->assertOk()->assertDontSee(route('hr.leave'), false);
        $this->get('/hr')->assertForbidden();
        $this->read($outside, 'me')->assertForbidden();

        // A Rental Track admin is an ordinary staff member in HR until HR says otherwise.
        $admin = Staff::forceCreate(['name' => 'Rental admin', 'email' => uniqid().'@x.com', 'role' => 'admin', 'active' => true]);
        $this->actingAs($admin)->get('/hr')->assertOk();
        $this->read($admin, 'users_list')->assertForbidden();
    }

    public function test_timesheet_machine_list_is_own_fleet_only(): void
    {
        [$own, $cross] = ['OWN-'.uniqid(), 'XR-'.uniqid()];
        DB::table('machines')->insert([['unit_id' => $own, 'ownership' => 'own_fleet'], ['unit_id' => $cross, 'ownership' => 'cross_rent']]);
        $d = $this->workday();
        $units = $this->read($this->worker, 'week', ['d' => $d])->assertOk()->json('units');
        $this->assertContains($own, $units);
        $this->assertNotContains($cross, $units);

        // A cross rent or client's machine is typed in; it saves, and stays when the activity is edited.
        $xrent = ['machine_id' => $cross, 'owner' => 'XRent'] + $this->activity($d, 2);
        $this->send($this->worker, 'ts_item_save', $xrent)->assertOk();
        $id = DB::table('hr_timesheet_items')->where('machine_id', $cross)->value('id');
        $this->assertNotNull($id);
        $this->send($this->worker, 'ts_item_save', ['id' => $id, 'hours' => 3] + $xrent)->assertOk();
        $this->assertDatabaseHas('hr_timesheet_items', ['id' => $id, 'machine_id' => $cross, 'owner_name' => 'XRent', 'hours' => 3]);
    }

    public function test_leave_request_approval_and_privacy(): void
    {
        $y = (int) date('Y') + 1; // next year, so this does not depend on today's date
        $file = UploadedFile::fake()->image('mc.jpg');
        $this->actingAs($this->worker)->post(route('hr.api', 'leave_add'), ['type' => 'medical', 'start_date' => "$y-03-02", 'end_date' => "$y-03-03", 'days' => 2, 'attachment' => $file], ['Accept' => 'application/json'])
            ->assertOk();
        $id = DB::table('hr_leaves')->where('user_id', $this->worker->id)->value('id');
        $this->assertSame(1, DB::table('user_notifications')->where('staff_id', $this->boss->id)->where('type', 'hr_request')->count());
        $this->send($this->worker, 'leave_add', ['type' => 'annual', 'start_date' => "$y-03-03", 'end_date' => "$y-03-04", 'days' => 2])->assertStatus(409);

        // The medical certificate opens for the person, the supervisor and HR only.
        $url = route('hr.attachment', $id);
        $this->actingAs($this->worker)->get($url)->assertOk();
        $this->actingAs($this->boss)->get($url)->assertOk();
        $this->actingAs($this->hr)->get($url)->assertOk();
        $this->actingAs($this->other)->get($url)->assertForbidden();
        File::delete(storage_path('app/hr/'.substr(DB::table('hr_leaves')->where('id', $id)->value('attachment'), 6)));

        // Others see "other" instead of medical.
        $this->read($this->other, 'leave_sched', ['from' => "$y-03-01", 'weeks' => 8])->assertOk()->assertJsonPath('lv.0.type', 'other');
        $this->read($this->hr, 'leave_sched', ['from' => "$y-03-01", 'weeks' => 8])->assertJsonPath('lv.0.type', 'medical');

        $this->send($this->worker, 'decide', ['kind' => 'lv', 'id' => $id, 'decision' => 'approved'])->assertForbidden();
        $stranger = $this->person('Stranger', 'supervisor');
        $this->send($stranger, 'decide', ['kind' => 'lv', 'id' => $id, 'decision' => 'approved'])->assertForbidden();
        $this->read($stranger, 'pending')->assertOk()->assertJsonCount(0, 'lv');
        $this->read($this->boss, 'pending')->assertJsonCount(1, 'lv')->assertJsonPath('lv.0.name', 'Wan Worker');
        $this->send($this->boss, 'decide', ['kind' => 'lv', 'id' => $id, 'decision' => 'approved'])->assertOk();
        $this->send($this->boss, 'decide', ['kind' => 'lv', 'id' => $id, 'decision' => 'rejected'])->assertStatus(409);
        $this->assertSame(1, DB::table('user_notifications')->where('staff_id', $this->worker->id)->where('type', 'hr_decision')->count());
        $this->send($this->worker, 'cancel', ['kind' => 'lv', 'id' => $id])->assertOk();
        $this->assertSame('cancelled', DB::table('hr_leaves')->where('id', $id)->value('status'));
    }

    public function test_leave_schedule_lists_everyone_and_keeps_private_types_private(): void
    {
        $this->actingAs($this->worker)->get('/hr/leave-schedule')->assertOk()->assertSee('data-page="sch"', false);
        $leave = fn (Staff $s, string $type, string $from, string $to, string $status) => DB::table('hr_leaves')->insert(['user_id' => $s->id, 'type' => $type,
            'start_date' => $from, 'end_date' => $to, 'days' => 1, 'remarks' => 'secret', 'address' => '', 'status' => $status]);
        // Wed 5 Jan 2050: the window is Mon 3 Jan to Sun 30 Jan.
        $leave($this->other, 'medical', '2050-01-01', '2050-01-03', 'approved');
        $leave($this->other, 'annual', '2050-01-30', '2050-02-02', 'pending');
        $leave($this->other, 'annual', '2050-01-12', '2050-01-12', 'rejected');
        $leave($this->other, 'annual', '2050-01-31', '2050-01-31', 'approved');
        $gone = $this->person('Gone', 'staff');
        $leave($gone, 'annual', '2050-01-10', '2050-01-10', 'approved');
        $gone->forceFill(['active' => false])->save();
        DB::table('hr_timeoffs')->insert(['user_id' => $this->worker->id, 'off_date' => '2050-01-06', 'start_time' => '09:00', 'end_time' => '11:00', 'hours' => 2, 'remarks' => '', 'status' => 'approved']);

        $r = $this->read($this->worker, 'leave_sched', ['from' => '2050-01-05'])->assertOk()->assertDontSee('secret')
            ->assertJson(['from' => '2050-01-03', 'to' => '2050-01-30', 'weeks' => 4]);
        $this->assertSame([['other', 'approved'], ['annual', 'pending']], array_map(fn ($l) => [$l['type'], $l['status']], $r->json('lv')));
        $this->assertSame([$this->worker->id], array_column($r->json('off'), 'pid'));
        $names = array_column($r->json('people'), 'name');
        $this->assertContains('Boss', $names); // people without leave have a row too
        $this->assertNotContains('Gone', $names);

        $this->assertSame('medical', $this->read($this->hr, 'leave_sched', ['from' => '2050-01-05'])->json('lv.0.type'));
        $this->assertSame('medical', $this->read($this->other, 'leave_sched', ['from' => '2050-01-05'])->json('lv.0.type'));
        $this->assertSame('2050-03-27', $this->read($this->worker, 'leave_sched', ['from' => '2050-01-03', 'weeks' => 12])->json('to'));
        $this->read($this->worker, 'leave_sched', ['from' => 'x'])->assertStatus(422);
    }

    public function test_no_supervisor_means_hr_admins_are_told(): void
    {
        $y = (int) date('Y') + 1;
        $this->send($this->other, 'leave_add', ['type' => 'annual', 'start_date' => "$y-04-01", 'end_date' => "$y-04-01", 'days' => 1])->assertOk();
        $this->assertSame(1, DB::table('user_notifications')->where('staff_id', $this->hr->id)->where('type', 'hr_request')->count());
        $this->assertSame(0, DB::table('user_notifications')->where('staff_id', $this->boss->id)->count());
    }

    public function test_waiting_requests_follow_the_supervisor_set_now(): void
    {
        $y = (int) date('Y') + 1;
        foreach ([$this->worker, $this->other] as $s) {
            $this->send($s, 'leave_add', ['type' => 'annual', 'start_date' => "$y-04-01", 'end_date' => "$y-04-01", 'days' => 1])->assertOk();
        }
        $names = fn (Staff $s, array $q = []) => collect($this->read($s, 'pending', $q)->assertOk()->json('lv'))->pluck('user_id')
            ->intersect([$this->worker->id, $this->other->id])->sort()->values()->all();
        $waiting = function (Staff $s) {
            $this->refreshPerson();

            return $this->read($s, 'badge')->json('approvals');
        };
        $move = function (?int $sup) {
            DB::table('hr_profiles')->where('staff_id', $this->worker->id)->update(['supervisor_id' => $sup]);
            $this->refreshPerson();
        };
        [$w, $o] = [$this->worker->id, $this->other->id];

        // An HR admin only gets people without a supervisor, unless they ask for everyone.
        $this->assertSame([$w], $names($this->boss));
        $this->assertSame([$o], $names($this->hr));
        $this->assertSame([$w, $o], $names($this->hr, ['all' => 1]));
        $this->assertSame([$w], $names($this->boss, ['all' => 1])); // a supervisor cannot

        // Moved to the HR admin and away again: the waiting request goes along, and so does the number.
        $before = $waiting($this->hr);
        $move($this->hr->id);
        $this->assertSame([[], [$w, $o], $before + 1], [$names($this->boss), $names($this->hr), $waiting($this->hr)]);
        $new = $this->person('New boss', 'supervisor');
        $move($new->id);
        $this->assertSame([[$w], [$o], $before, 1], [$names($new), $names($this->hr), $waiting($this->hr), $waiting($new)]);

        // A supervisor who left does not leave requests stuck: they go to the HR admins, who are told too.
        Staff::whereKey($new->id)->update(['active' => false]);
        $this->refreshPerson();
        $this->assertSame([$w, $o], $names($this->hr));
        $this->assertContains($this->hr->id, Hr::approversOf($w));
        $this->assertNotContains($new->id, Hr::approversOf($w));
    }

    public function test_dashboard_shows_approved_and_pending_leave(): void
    {
        $today = date('Y-m-d');
        $next = date('Y-m-d', strtotime('+1 day'));
        $leave = fn (Staff $s, string $type, string $from, string $to, string $status) => DB::table('hr_leaves')->insert(['user_id' => $s->id, 'type' => $type,
            'start_date' => $from, 'end_date' => $to, 'days' => 1, 'remarks' => 'secret', 'address' => '', 'status' => $status]);
        $leave($this->boss, 'medical', $today, $today, 'pending');
        $leave($this->worker, 'annual', $today, $next, 'approved');
        $leave($this->other, 'annual', $today, $next, 'rejected');
        $leave($this->other, 'annual', $next, $next, 'pending');
        $gone = $this->person('Gone', 'staff');
        $leave($gone, 'annual', $today, $next, 'pending');
        $gone->forceFill(['active' => false])->save();

        $list = fn ($r, string $day) => array_map(fn ($p) => [$p['name'], $p['type'], $p['status']], $r->json($day));
        $r = $this->read($this->other, 'today')->assertOk()->assertDontSee('secret');
        $this->assertSame([[$this->worker->name, 'annual', 'approved'], [$this->boss->name, 'other', 'pending']], $list($r, 'today')); // approved first, private type hidden
        $this->assertSame([[$this->worker->name, 'annual', 'approved'], [$this->other->name, 'annual', 'pending']], $list($r, 'tomorrow'));
        $this->assertSame('medical', $this->read($this->hr, 'today')->json('today.1.type'));
    }

    public function test_leave_year_sums(): void
    {
        $this->assertSame([14, true], Hr::entitlement(null, 2026));
        $this->assertSame([14, false], Hr::entitlement('2021-01-02', 2026));
        $this->assertSame([18, false], Hr::entitlement('2021-01-01', 2026));
        $this->assertSame([18, false], Hr::entitlement('2016-01-01', 2026));
        $this->assertSame([21, false], Hr::entitlement('2015-12-31', 2026));

        // 18 entitled (joined 2018) + 12 accumulated + 3 previous year, 7 taken: clears the 3, then 4 of accumulated.
        $y = (int) date('Y');
        DB::table('hr_leave_years')->insert(['user_id' => $this->worker->id, 'year' => $y, 'entitled' => 18, 'accumulated' => 12, 'prev' => 3]);
        DB::table('hr_leaves')->insert(['user_id' => $this->worker->id, 'type' => 'annual', 'start_date' => "$y-02-02", 'end_date' => "$y-02-08", 'days' => 7, 'status' => 'approved']);
        Hr::flush();
        $l = Hr::leaveYear($this->worker->id, $y);
        $this->assertEquals([33, 7, 26], [$l['total'], $l['used'], $l['balance']]);
        $this->assertEquals(['P' => 0, 'A' => 6, 'E' => 9, 'all' => 15], $l['forfeit']);
        $next = Hr::leaveYear($this->worker->id, $y + 1);
        $this->assertEquals([2, 9], [$next['A'], $next['P']]);
    }

    public function test_every_eight_hours_of_time_off_becomes_a_day(): void
    {
        $y = (int) date('Y') + 1;
        $off = fn (string $d, string $s, string $e, array $more = []) => $this->send($this->worker, 'timeoff_add', ['off_date' => "$y-$d", 'start_time' => $s, 'end_time' => $e] + $more);
        $off('01-05', '09:00', '15:00')->assertOk();
        $off('01-05', '14:00', '16:00')->assertStatus(409);
        $off('01-06', '09:00', '18:00')->assertStatus(422);
        $off('01-06', '09:00', '12:00')->assertStatus(409)->assertJson(['needs_confirm' => true, 'days' => 1, 'new_counter' => 1]);
        $off('01-06', '09:00', '12:00', ['confirm' => 1])->assertOk();
        DB::table('hr_timeoffs')->where('user_id', $this->worker->id)->update(['status' => 'approved']);
        Hr::flush();
        $this->assertEquals(1, Hr::leaveYear($this->worker->id, $y)['used']);
        $this->assertEquals([['date' => "$y-01-06", 'type' => 'annual']], Hr::conversions($this->worker->id));
    }

    public function test_timesheet_day(): void
    {
        $d = $this->workday();
        $this->send($this->worker, 'ts_submit', ['date' => $d])->assertStatus(422);
        $this->send($this->worker, 'ts_item_save', $this->activity($d, 10))->assertOk();
        $this->send($this->worker, 'ts_item_save', $this->activity($d, 15))->assertStatus(422);
        $this->send($this->worker, 'ts_item_save', ['activity' => 'Nope'] + $this->activity($d, 1))->assertStatus(422);
        $this->send($this->worker, 'ts_submit', ['date' => $d])->assertOk();
        $this->send($this->worker, 'ts_item_save', $this->activity($d, 1))->assertStatus(409);
        $this->send($this->worker, 'ts_recall', ['date' => $d])->assertOk();
        $this->send($this->worker, 'ts_submit', ['date' => $d])->assertOk();

        $this->read($this->boss, 'pending')->assertJsonPath('ts.0.n', 8)->assertJsonPath('ts.0.x15', 2);
        $id = DB::table('hr_timesheets')->where('user_id', $this->worker->id)->value('id');
        $this->send($this->boss, 'decide', ['kind' => 'ts', 'id' => $id, 'decision' => 'approved'])->assertOk();
        [$y, $m] = explode('-', $d);
        $row = collect($this->read($this->hr, 'report', ['y' => $y, 'm' => (int) $m])->json())->firstWhere('id', $this->worker->id);
        $this->assertEquals([10, 8, 2, 0], [$row['total'], $row['n'], $row['x15'], $row['x2']]);

        // Three days late needs "late creation", and is counted.
        $old = date('Y-m-d', strtotime('-10 days'));
        $this->send($this->worker, 'ts_item_save', $this->activity($old, 2))->assertStatus(422)->assertJson(['needs_late' => true]);
        $this->send($this->worker, 'ts_item_save', ['late' => 1] + $this->activity($old, 2))->assertOk();
        $this->read($this->worker, 'week', ['start' => $old])->assertOk()->assertJsonPath('late.year', 1);
        $this->send($this->worker, 'ts_item_save', $this->activity(date('Y-m-d', strtotime('+1 day')), 2))->assertStatus(422);

        // A locked month cannot be changed.
        $this->send($this->hr, 'lock_set', ['ym' => substr($d, 0, 7), 'lock' => 1])->assertOk();
        $this->send($this->hr, 'admin_ts_set', ['user_id' => $this->worker->id, 'work_date' => $d, 'status' => 'rejected'])->assertStatus(423);
    }

    /** zul 29 Dec (update-153): the supervisor's reject comments stay until the day is approved. */
    public function test_reject_comments_stay_until_approval(): void
    {
        $d = $this->workday();
        $notes = function (Staff $as) use ($d): array {
            $day = collect($this->read($as, 'week', ['start' => $d])->assertOk()->json('days'))->firstWhere('date', $d);

            return array_column($day['rejects'], 'note');
        };
        $sheet = fn () => DB::table('hr_timesheets')->where('user_id', $this->worker->id)->where('work_date', $d);
        $decide = fn (string $dec, string $note = '') => $this->send($this->boss, 'decide', ['kind' => 'ts', 'id' => $sheet()->value('id'), 'decision' => $dec, 'note' => $note])->assertOk();
        $submit = fn () => $this->send($this->worker, 'ts_submit', ['date' => $d])->assertOk();

        $this->send($this->worker, 'ts_item_save', $this->activity($d, 8))->assertOk();
        $submit();
        $this->read($this->boss, 'pending')->assertJsonPath('ts.0.rejects', []);
        $decide('rejected', 'Wrong machine ID');
        $this->assertSame(['Wrong machine ID'], $notes($this->worker));

        // Sent again, recalled and sent once more: still there for both.
        $submit();
        $this->assertSame(['Wrong machine ID'], $notes($this->worker));
        $this->read($this->boss, 'pending')->assertJsonPath('ts.0.rejects.0.note', 'Wrong machine ID')->assertJsonPath('ts.0.rejects.0.by', 'Boss');
        $this->send($this->worker, 'ts_recall', ['date' => $d])->assertOk();
        $this->assertSame(['Wrong machine ID'], $notes($this->worker));

        // Removing every activity deletes the timesheet, but not the comments.
        $this->send($this->worker, 'ts_item_del', ['id' => DB::table('hr_timesheet_items')->where('ts_id', $sheet()->value('id'))->value('id')])->assertOk();
        $this->assertFalse($sheet()->exists());
        $this->assertSame(['Wrong machine ID'], $notes($this->worker));

        // A second rejection adds to the first.
        $this->send($this->worker, 'ts_item_save', $this->activity($d, 7))->assertOk();
        $submit();
        $decide('rejected', 'Hours do not match');
        $submit();
        $this->read($this->boss, 'pending')->assertJsonCount(2, 'ts.0.rejects');
        $this->assertSame([], $notes($this->other));

        // HR sending it back to pending keeps them; approval ends them, and they do not come back later.
        [$y, $m] = explode('-', $d);
        $row = fn () => collect($this->read($this->hr, 'summary', ['user_id' => $this->worker->id, 'y' => $y, 'm' => (int) $m])->assertOk()->json('rows'))->firstWhere('work_date', $d);
        $this->send($this->hr, 'admin_ts_set', ['user_id' => $this->worker->id, 'work_date' => $d, 'status' => 'pending'])->assertOk();
        $this->assertCount(2, $row()['rejects']);
        $decide('approved');
        $this->assertSame([], $notes($this->worker));
        $this->send($this->hr, 'admin_ts_set', ['user_id' => $this->worker->id, 'work_date' => $d, 'status' => 'pending'])->assertOk();
        $this->assertSame([], $row()['rejects']);
        $decide('rejected', 'New reason');
        $this->assertSame(['New reason'], $notes($this->worker));
        $this->send($this->hr, 'admin_ts_set', ['user_id' => $this->worker->id, 'work_date' => $d, 'status' => 'approved'])->assertOk();
        $this->assertSame([], $notes($this->worker));
    }

    public function test_overtime_split(): void
    {
        $w = Hr::workTime('office');
        $this->assertEquals([8, 2, 0], Hr::split('2026-12-22', 10, $w, []));
        $this->assertEquals([0, 5, 0], Hr::split('2026-12-20', 5, $w, []));
        $this->assertEquals([0, 0, 5], Hr::split('2026-12-25', 5, $w, ['2026-12-25' => 'Christmas']));
    }

    public function test_clock_in_and_out_with_selfie(): void
    {
        $img = imagecreatetruecolor(320, 240);
        ob_start();
        imagejpeg($img);
        $photo = 'data:image/jpeg;base64,'.base64_encode(ob_get_clean());
        $this->send($this->worker, 'clock', ['dir' => 'out', 'photo' => $photo])->assertStatus(409);
        $this->send($this->worker, 'clock', ['dir' => 'in', 'photo' => 'data:image/jpeg;base64,xxxx'])->assertStatus(422);
        $this->send($this->worker, 'clock', ['dir' => 'in', 'photo' => $photo])->assertOk();
        $this->send($this->worker, 'clock', ['dir' => 'in', 'photo' => $photo])->assertStatus(409);
        $this->send($this->worker, 'clock', ['dir' => 'out', 'photo' => $photo])->assertOk();
        $row = DB::table('hr_attendance')->where('user_id', $this->worker->id)->first();
        $this->actingAs($this->boss)->get(route('hr.selfie', [$row->id, 'in']))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->actingAs($this->other)->get(route('hr.selfie', [$row->id, 'in']))->assertForbidden();
        foreach ([$row->in_photo, $row->out_photo] as $ref) {
            File::delete(storage_path('app/hr/'.substr($ref, 6)));
        }
    }

    public function test_hr_admin_settings_and_staff(): void
    {
        $edit = ['id' => $this->other->id, 'short_name' => 'Oth', 'role' => 'staff', 'work_type' => 'workshop', 'supervisor_id' => $this->boss->id, 'join_date' => '2020-05-01', 'in_hr' => 1];
        $this->send($this->boss, 'user_save', $edit)->assertForbidden();
        $this->send($this->hr, 'user_save', $edit)->assertOk();
        $this->assertSame($this->boss->id, Hr::value('SELECT supervisor_id FROM hr_people WHERE id=? AND name=?', [$this->other->id, 'Oth']));
        $this->send($this->hr, 'user_save', ['id' => $this->hr->id, 'in_hr' => 0] + $edit)->assertStatus(422);
        $this->send($this->hr, 'user_save', ['id' => $this->boss->id, 'supervisor_id' => ''] + $edit)->assertStatus(409);

        $types = $this->read($this->hr, 'wt_get')->assertOk()->json('types');
        $post = array_map(fn ($t) => ['code' => $t['work_type'], 'label' => $t['label'], 'days' => $t['days']], $types);
        $this->send($this->hr, 'wt_set', ['types' => $post])->assertOk();
        $this->assertSame($types, $this->read($this->hr, 'wt_get')->json('types'));
        $this->send($this->hr, 'wt_set', ['types' => [$post[0]]])->assertStatus(409); // workshop is in use

        foreach (['opt_list', 'audit_list', 'lock_list', 'checklist', 'users_list'] as $a) {
            $this->read($this->hr, $a)->assertOk();
        }
        $this->send($this->hr, 'leave_set', ['user_id' => $this->other->id, 'year' => 2026, 'accumulated' => '5'])->assertOk();
        $this->read($this->hr, 'summary', ['user_id' => $this->other->id, 'y' => 2026, 'm' => 12])->assertOk()->assertJsonPath('lb.A', 5);
        $this->send($this->hr, 'opt_save', ['kind' => 'site', 'label' => 'New yard', 'ask' => 1])->assertOk();
        $id = DB::table('hr_ts_options')->where('label', 'New yard')->value('id');
        $this->send($this->hr, 'opt_move', ['id' => $id, 'dir' => -1])->assertOk();
        $this->send($this->hr, 'opt_del', ['id' => $id])->assertOk();
        $this->send($this->hr, 'mail_test', ['staff_id' => $this->worker->id])->assertOk()->assertJsonCount(1, 'sent_to');
        $this->read($this->hr, 'lock_set')->assertStatus(405);
    }

    public function test_hr_admin_access_levels(): void
    {
        $reads = ['users_list' => [], 'leave_get' => ['user_id' => $this->other->id], 'wt_get' => [], 'opt_list' => [], 'summary' => ['user_id' => $this->other->id],
            'report' => [], 'checklist' => [], 'lock_list' => [], 'audit_list' => []];
        $viewer = $this->person('Vi Viewer', 'staff');

        // None: no menu entry, no page, no data.
        $this->actingAs($viewer)->get('/hr')->assertOk()->assertDontSee(route('hr.admin').'" ', false)->assertDontSee('>HR Admin</a>', false);
        $this->get('/hr/admin')->assertForbidden();
        $this->read($viewer, 'me')->assertJsonPath('admin_tabs', []);
        foreach ($reads as $a => $q) {
            $this->read($viewer, $a, $q)->assertForbidden();
        }

        // View: the tabs open, nothing can be changed, and nobody else's requests or medical certificates open up.
        $this->level($viewer, 'view');
        $this->refreshPerson();
        $this->actingAs($viewer)->get('/hr')->assertSee('>HR Admin</a>', false)->assertDontSee('>Approvals<', false);
        $this->get('/hr/admin')->assertOk();
        $this->read($viewer, 'me')->assertJsonPath('role', 'staff')->assertJsonPath('admin_tabs', array_values(array_diff(Hr::ADMIN_TABS, Hr::EDIT_ONLY_TABS)));
        $tabsOf = (new \ReflectionClassConstant(\App\Http\Controllers\HrApiController::class, 'ADMIN_READS'))->getValue();
        foreach ($reads as $a => $q) {
            $this->read($viewer, $a, $q)->assertStatus(array_diff($tabsOf[$a], Hr::EDIT_ONLY_TABS) ? 200 : 403);
        }
        foreach (['lock_set', 'admin_ts_set', 'admin_req_status', 'user_save', 'leave_set', 'wt_set', 'mail_test', 'opt_save', 'opt_del', 'opt_move', 'hol_add', 'hol_del'] as $a) {
            $this->send($viewer, $a, ['id' => $viewer->id, 'ym' => '2026-01', 'lock' => 1])->assertForbidden();
        }
        $this->read($viewer, 'me')->assertJsonPath('admin_tabs', ['sum', 'rep', 'end', 'audit']);
        // Monthly summary's Name list: active staff only (update-155). The Staff tab still gets everyone.
        $left = $this->person('Lee Left', 'staff');
        $left->forceFill(['active' => false])->save();
        $outside = $this->person('Olly Outside', 'staff');
        DB::table('hr_profiles')->where('staff_id', $outside->id)->update(['in_hr' => 0]);
        $list = collect($this->read($viewer, 'users_list')->json());
        $this->assertSame(['id', 'name', 'needs_timesheet', 'active'], array_keys($list[0]));
        $this->assertContains($viewer->id, $list->pluck('id'));
        $this->assertEmpty($list->pluck('id')->intersect([$left->id, $outside->id]));
        $this->assertCount(2, collect($this->read($this->hr, 'users_list')->json())->whereIn('id', [$left->id, $outside->id])->where('active', 0));
        $this->read($viewer, 'pending')->assertForbidden();
        $id = DB::table('hr_leaves')->insertGetId(['user_id' => $this->other->id, 'type' => 'medical', 'start_date' => '2026-02-02', 'end_date' => '2026-02-02', 'days' => 1, 'attachment' => 'local:x.jpg']);
        $this->get(route('hr.attachment', $id))->assertForbidden();
        $feb = ['user_id' => $this->other->id, 'y' => 2026, 'm' => 2];
        if (! in_array('sum', Hr::EDIT_ONLY_TABS, true)) {
            $this->assertNull($this->read($viewer, 'summary', $feb)->json('lv.0.attachment'));
        }
        $this->assertNotNull($this->read($this->hr, 'summary', $feb)->json('lv.0.attachment'));

        // Edit: every tab, and changes.
        $this->level($viewer, 'edit');
        $this->read($viewer, 'me')->assertJsonPath('role', 'admin')->assertJsonPath('admin_tabs', Hr::ADMIN_TABS);
        foreach ($reads as $a => $q) {
            $this->read($viewer, $a, $q)->assertOk();
        }
        $this->send($viewer, 'hol_add', ['hdate' => '2031-01-01', 'name' => 'Test'])->assertOk();
    }

    public function test_hr_admin_level_is_set_in_the_staff_form(): void
    {
        $admin = $this->person('Rental admin', 'staff', null, 'admin');
        $level = fn (Staff $s) => \App\Support\Access::levelsFor($s->fresh())['hr_admin'];
        $save = fn (Staff $s, array $data) => $this->send($admin, 'user_save', $data + ['id' => $s->id, 'name' => $s->name, 'email' => $s->email, 'active' => 1, 'app_role' => 'service', 'access' => 'custom']);
        $all = fn (string $hr) => ['m' => ['hr_admin' => $hr] + \App\Support\Access::roleDefaults()['service']];
        $this->assertSame('none', $level($admin));

        $save($this->worker, $all('view'))->assertOk();
        $this->assertSame('view', $level($this->worker));
        $this->assertTrue(DB::table('hr_audit_log')->where('detail', 'Wan Worker: none to view')->exists());
        // Unticking Customized Access, or changing the role, leaves HR Admin alone.
        $save($this->worker, ['access' => 'default', 'app_role' => 'sales'])->assertOk();
        $this->assertSame('view', $level($this->worker));

        // The last person with Edit keeps it until someone else has it.
        DB::table('staff_access')->where('module', 'hr_admin')->where('level', 'edit')->where('staff_id', '<>', $this->hr->id)->delete();
        $save($this->hr, $all('none'))->assertStatus(422);
        $this->assertSame('edit', $level($this->hr));
        $save($this->worker, $all('edit'))->assertOk();
        $save($this->hr, $all('none'))->assertOk();
        $this->assertSame('none', $level($this->hr));
    }

    public function test_account_with_hr_records_is_kept(): void
    {
        DB::table('hr_leaves')->insert(['user_id' => $this->worker->id, 'type' => 'annual', 'start_date' => '2026-02-02', 'end_date' => '2026-02-02', 'days' => 1]);
        $admin = Staff::forceCreate(['name' => 'Admin', 'email' => uniqid().'@x.com', 'role' => 'admin', 'active' => true]);
        $this->send($admin, 'user_remove', ['id' => $this->worker->id])->assertStatus(409);
        $this->assertNotNull($this->worker->fresh());
        $this->send($this->hr, 'user_remove', ['id' => $this->other->id])->assertForbidden(); // needs the Admin role
        $this->send($admin, 'user_remove', ['id' => $this->other->id])->assertOk();
        $this->assertNull(Staff::find($this->other->id));
    }

    public function test_hr_admin_chooses_who_submits_timesheets(): void
    {
        $d = $this->workday();
        $save = fn (array $more) => $this->send($this->hr, 'user_save', $more + ['id' => $this->worker->id, 'role' => 'staff', 'work_type' => 'office', 'short_name' => 'Wan',
            'join_date' => '2018-01-01', 'supervisor_id' => $this->boss->id, 'in_hr' => 1]);
        $row = fn () => collect($this->read($this->hr, 'users_list')->json())->firstWhere('id', $this->worker->id);
        $next = date('Y-m', strtotime('first day of next month')); // nobody has timesheets there
        $checklist = fn () => $this->read($this->hr, 'checklist', ['ym' => $next])->json();
        $report = fn (int $y, int $m) => array_column($this->read($this->hr, 'report', ['y' => $y, 'm' => $m])->json(), 'id');

        // Everyone submits until HR changes it.
        $this->assertEquals(1, $row()['needs_timesheet']);
        $this->send($this->worker, 'ts_item_save', $this->activity($d, 8))->assertOk();
        $this->send($this->worker, 'ts_submit', ['date' => $d])->assertOk();
        $this->assertContains('Wan Worker', $checklist()['missing']);
        $this->assertContains($this->worker->id, $report((int) substr($next, 0, 4), (int) substr($next, 5)));

        $this->send($this->boss, 'user_save', ['id' => $this->worker->id, 'needs_timesheet' => 0])->assertStatus(403);
        $save(['needs_timesheet' => 0])->assertOk();
        $this->assertEquals(0, $row()['needs_timesheet']);
        $this->assertStringContainsString('no timesheets', DB::table('hr_audit_log')->orderByDesc('id')->value('detail'));
        $save([])->assertOk(); // a page opened before the update does not send the setting
        $this->assertEquals(0, $row()['needs_timesheet']);

        // Not missing, not in an empty month's report, but still in the month that has a timesheet.
        $this->assertNotContains('Wan', $checklist()['missing']);
        $this->assertContains('Wan', $checklist()['exempt']);
        $this->assertNotContains($this->worker->id, $report((int) substr($next, 0, 4), (int) substr($next, 5)));
        $this->assertContains($this->worker->id, $report((int) substr($d, 0, 4), (int) substr($d, 5, 2)));

        // No menu entry or reminders; the old timesheet can be looked at but nothing can be sent.
        $this->refreshPerson();
        $this->actingAs($this->worker)->get('/hr')->assertOk()->assertDontSee('href="'.route('hr.timesheet').'"', false)->assertSee('Attendance</a>', false);
        $this->assertArrayNotHasKey('hr_timesheet', \App\Support\Shortcuts::choices($this->worker));
        $this->assertSame(0, $this->read($this->worker, 'today')->json('missing_days'));
        $this->read($this->worker, 'week', ['start' => $d])->assertOk()->assertJson(['needed' => false]);
        foreach (['ts_item_save' => $this->activity($d, 1), 'ts_submit' => ['date' => $d], 'ts_recall' => ['date' => $d]] as $action => $data) {
            $this->send($this->worker, $action, $data)->assertStatus(403);
        }

        $save(['needs_timesheet' => 1])->assertOk();
        $this->refreshPerson();
        $this->actingAs($this->worker)->get('/hr')->assertSee('href="'.route('hr.timesheet').'"', false);
        $this->send($this->worker, 'ts_recall', ['date' => $d])->assertOk();
    }

    /** HR records are remembered per request; the page test above needs a clean one. */
    public function test_timesheet_page_lists_only_own_timesheets_by_month(): void
    {
        $sheet = fn (Staff $s, string $d, string $status) => DB::table('hr_timesheets')->insertGetId(['user_id' => $s->id, 'work_date' => $d, 'status' => $status, 'hours' => 8]);
        $mine = $sheet($this->worker, '2025-03-04', 'approved');
        $draft = $sheet($this->worker, '2025-03-05', 'draft');
        $boss = $sheet($this->boss, '2025-03-07', 'pending');
        $april = $sheet($this->worker, '2025-04-01', 'pending');
        $ids = fn (Staff $s, int $m = 3) => array_column($this->read($s, 'sheets', ['y' => 2025, 'm' => $m])->assertOk()->json('rows'), 'id');

        $this->assertSame([$draft, $mine], $ids($this->worker)); // newest first, days not sent yet included
        $this->assertSame([$april], $ids($this->worker, 4));
        $this->assertSame([$boss], $ids($this->boss)); // not the team's
        $this->assertSame([], $ids($this->hr)); // nor everyone's

        // The supervisor still decides the team's days in Approvals.
        $this->assertContains($april, array_column($this->read($this->boss, 'pending')->json('ts'), 'id'));
        $this->send($this->boss, 'decide', ['kind' => 'ts', 'id' => $april, 'decision' => 'approved'])->assertOk();

        // A supervisor who sends no timesheets has no Timesheet page in the menu.
        DB::table('hr_profiles')->where('staff_id', $this->boss->id)->update(['needs_timesheet' => 0]);
        $this->refreshPerson();
        $this->actingAs($this->boss)->get('/hr')->assertDontSee('href="'.route('hr.timesheet').'"', false)->assertSee('href="'.route('hr.approvals').'"', false);

        // Back from a day's week leads to the list.
        $this->actingAs($this->worker)->get('/hr/timesheet')->assertSee('<a href="'.route('hr').'" aria-label="Back"', false);
        $this->get('/hr/timesheet?d=2025-03-04')->assertSee('<a href="'.route('hr.timesheet').'" aria-label="Back"', false);
    }

    public function test_monthly_summary_shows_leave_made_from_time_off(): void
    {
        foreach (['2025-02-10', '2025-02-11', '2025-03-03', '2025-03-05', '2025-03-06'] as $d) {
            DB::table('hr_timeoffs')->insert(['user_id' => $this->worker->id, 'off_date' => $d, 'start_time' => '09:00', 'end_time' => '13:00', 'hours' => 4, 'status' => $d === '2025-03-06' ? 'pending' : 'approved']);
        }
        $this->read($this->hr, 'summary', ['user_id' => $this->worker->id, 'y' => 2025, 'm' => 3])->assertOk()
            ->assertJsonPath('conv', [['date' => '2025-03-05', 'type' => 'annual']])->assertJsonPath('conv_prev', 1);
        $this->read($this->hr, 'summary', ['user_id' => $this->worker->id, 'y' => 2025, 'm' => 4])->assertJsonPath('conv', [])->assertJsonPath('conv_prev', 1);
    }

    private function refreshPerson(): void
    {
        $this->app->instance('request', \Illuminate\Http\Request::create('/'));
    }

    public function test_settings_page_shows_each_person_their_own_sections(): void
    {
        $admin = $this->person('Ad Min', 'staff', null, 'admin');
        $this->get('/login');
        // An admin without HR Admin Edit: no work time or activity types.
        $this->actingAs($admin)->get('/settings')->assertRedirect('/settings/emails');
        $this->get('/settings/emails')->assertOk()->assertSee('settings/access')->assertSee('settings/drive')->assertDontSee('settings/work-time');
        $this->get('/settings/work-time')->assertForbidden();
        $this->get('/services')->assertSee('>Settings</h2>', false);
        $this->get('/profile')->assertSee(route('settings').'"', false);

        // An HR admin who is not an admin: only those two.
        $this->actingAs($this->hr)->get('/settings')->assertRedirect('/settings/work-time');
        $this->get('/settings/work-time')->assertOk()->assertSee('data-page="work"', false)->assertDontSee('settings/access');
        $this->get('/settings/activity-types')->assertOk()->assertSee('data-page="opts"', false);
        foreach (['emails', 'access', 'drive'] as $p) {
            $this->get("/settings/$p")->assertForbidden();
        }
        $this->post('/settings/access', ['role' => 'service'])->assertForbidden();

        // Everyone else: no Settings at all.
        $this->actingAs($this->worker)->get('/settings')->assertForbidden();
        $this->get('/settings/activity-types')->assertForbidden();
        $this->get('/services')->assertDontSee('>Settings</h2>', false);
        $this->get('/profile')->assertDontSee(route('settings').'"', false);
    }

    public function test_role_default_changes_reach_only_people_on_the_default(): void
    {
        $admin = $this->person('Ad Min', 'staff', null, 'admin');
        DB::table('staff_access')->insert(['staff_id' => $this->other->id, 'module' => 'accounts', 'level' => 'view']);
        $levels = fn (Staff $s) => \App\Support\Access::levelsFor($s->fresh());
        $was = $levels($this->other);
        $new = array_diff_key(\App\Support\Access::roleDefaults()['service'], ['hr_admin' => 1]);
        $new['rental'] = 'none';
        $this->get('/login');
        $this->actingAs($admin)->get('/settings/access?role=service')->assertOk()->assertDontSee('m[hr_admin]', false);
        $this->post('/settings/access', ['role' => 'service', 'm' => ['rental' => 'none']])->assertSessionHasErrors();
        $this->post('/settings/access', ['role' => 'service', 'm' => $new + ['hr_admin' => 'edit']])->assertSessionHas('status');
        $this->assertSame('none', $levels($this->worker)['rental']);
        $this->assertSame('none', $levels($this->worker)['hr_admin']);
        $this->assertEquals($was, $levels($this->other));
        $this->assertSame('Service. Rental jobs: view to none', DB::table('hr_audit_log')->orderByDesc('id')->value('detail'));
    }

    public function test_staff_are_added_and_given_access_in_hr_admin(): void
    {
        $admin = $this->person('Ad Min', 'admin', null, 'admin');
        $levels = fn (int $id) => \App\Support\Access::levelsFor(Staff::find($id));
        $hr = ['role' => 'staff', 'work_type' => 'office', 'short_name' => 'Nina', 'supervisor_id' => $this->boss->id, 'in_hr' => 1, 'needs_timesheet' => 1];
        $new = $hr + ['id' => 0, 'name' => 'Nina New', 'email' => ' Nina.New@Equip-Inc.com', 'phone' => '012', 'active' => 1, 'app_role' => 'sales', 'access' => 'default', 'm' => ['hr_admin' => 'none', 'rental' => 'none']];

        $this->send($this->hr, 'user_save', $new)->assertForbidden(); // Edit on HR Admin alone does not hand out accounts
        $n = Staff::count();
        $this->send($admin, 'user_save', ['email' => 'nope'] + $new)->assertStatus(422);
        $this->send($admin, 'user_save', ['app_role' => 'boss'] + $new)->assertStatus(422);
        $this->send($admin, 'user_save', ['email' => $this->worker->email] + $new)->assertStatus(422)->assertJsonPath('error', 'Someone on the team already uses this email.');
        $this->send($admin, 'user_save', ['work_type' => 'nope'] + $new)->assertStatus(422); // fails after the account step: nothing is left behind
        $this->assertSame($n, Staff::count());

        $id = $this->send($admin, 'user_save', $new)->assertOk()->json('id');
        $p = Staff::find($id);
        $this->assertSame(['Nina New', 'nina.new@equip-inc.com', 'sales', 'Boss'], [$p->name, $p->email, $p->role, $p->supervisor]);
        $this->assertSame(\App\Support\Access::roleDefaults()['sales'], $levels($id)); // "default" ignores single levels
        $row = fn (Staff $as) => collect($this->read($as, 'users_list')->json())->firstWhere('id', $id);
        $this->assertSame([false, 'sales', $this->boss->id], [$row($admin)['custom'], $row($admin)['app_role'], $row($admin)['supervisor_id']]);
        $this->assertArrayNotHasKey('levels', $row($this->hr));

        // Custom, then back to the default.
        $own = ['rental' => 'view', 'move' => 'none', 'service' => 'none', 'accounts' => 'edit', 'back_charge' => 'none', 'master' => 'none', 'reports' => 'none', 'hr_admin' => 'view'];
        $this->send($admin, 'user_save', ['id' => $id, 'access' => 'custom', 'm' => $own] + $new)->assertOk();
        $this->assertEquals($own, $levels($id));
        $this->assertTrue($row($admin)['custom']);
        $this->send($admin, 'user_save', ['id' => $id, 'access' => 'custom', 'm' => ['rental' => 'view']] + $new)->assertStatus(422);
        $this->send($admin, 'user_save', ['id' => $id] + $new)->assertOk();
        $this->assertSame(\App\Support\Access::roleDefaults()['sales'], $levels($id));

        // HR admins keep the HR details, and cannot slip account changes in.
        $this->send($this->hr, 'user_save', ['id' => $id, 'short_name' => 'Nin'] + $hr)->assertOk();
        $this->send($this->hr, 'user_save', ['id' => $id, 'app_role' => 'admin'] + $hr)->assertForbidden();
        $this->send($this->hr, 'user_save', ['id' => $admin->id, 'email' => 'mine@x.com'] + $hr)->assertForbidden();
        $this->assertSame('sales', $p->fresh()->role);

        // Admins cannot lock themselves out.
        $me = ['id' => $admin->id, 'name' => $admin->name, 'email' => $admin->email, 'supervisor_id' => '', 'm' => ['hr_admin' => 'edit']];
        $this->send($admin, 'user_save', ['app_role' => 'admin', 'active' => 0] + $me + $new)->assertStatus(422);
        $this->send($admin, 'user_save', ['app_role' => 'sales'] + $me + $new)->assertStatus(422);
        $this->assertSame('admin', $admin->fresh()->role);
        $this->actingAs($this->hr)->get('/hr/admin')->assertDontSee('data-access', false);
        $this->actingAs($admin)->get('/hr/admin')->assertSee('data-access', false);
    }
}
