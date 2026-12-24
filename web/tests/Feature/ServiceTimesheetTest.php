<?php

namespace Tests\Feature;

use App\Hr\Hr;
use App\Models\InspectionReport;
use App\Models\Machine;
use App\Models\ServiceCall;
use App\Models\ServiceTask;
use App\Models\ServiceVisit;
use App\Models\Staff;
use App\Support\Checklists;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Service call visits, "who helped", and service work added to timesheets (update-77). */
class ServiceTimesheetTest extends TestCase
{
    use DatabaseTransactions;

    private Staff $ali;

    private Staff $abu;

    protected function setUp(): void
    {
        parent::setUp();
        Hr::flush();
        $this->ali = $this->person('Ali');
        $this->abu = $this->person('Abu');
        DB::table('hr_month_locks')->delete();
    }

    private function person(string $name, bool $inHr = true): Staff
    {
        $s = Staff::forceCreate(['name' => $name.' '.uniqid(), 'email' => uniqid().'@equip-inc.com', 'role' => 'service', 'active' => true, 'must_change_password' => false]);
        DB::table('hr_profiles')->insert(['staff_id' => $s->id, 'role' => 'staff', 'work_type' => 'workshop', 'in_hr' => $inHr]);

        return $s->fresh();
    }

    private function machine(string $owner = 'own_fleet'): Machine
    {
        return Machine::forceCreate(['unit_id' => 'TS-'.uniqid(), 'model' => 'GS-1930', 'machine_type' => 'scissor_lift', 'ownership' => $owner, 'in_fleet' => true]);
    }

    private function newCall(Machine $m): ServiceCall
    {
        return ServiceCall::create(['machine_id' => $m->id, 'reported_at' => now()->subDays(30), 'issue' => 'Not lifting', 'closed' => false]);
    }

    private function items(Staff $s): array
    {
        return DB::table('hr_timesheet_items as i')->join('hr_timesheets as t', 't.id', '=', 'i.ts_id')->where('t.user_id', $s->id)->orderBy('i.id')->get(['i.*', 't.work_date', 't.status', 't.hours as day_hours'])->all();
    }

    private function visit(ServiceCall $c, array $more = [])
    {
        return $this->actingAs($this->ali)->post("/service/calls/{$c->id}/visits", $more + ['visited_at' => now()->format('Y-m-d\TH:i'), 'attended_by' => $this->ali->name, 'work_done' => 'Checked valve']);
    }

    private function api(Staff $as, string $action, array $data = [])
    {
        return $this->actingAs($as)->postJson(route('hr.api', $action), $data);
    }

    public function test_each_visit_adds_an_activity_for_everyone_on_it(): void
    {
        $m = $this->machine();
        $c = $this->newCall($m);
        $this->visit($c, ['helpers' => [$this->abu->id]])->assertRedirect()->assertSessionHas('status', fn ($s) => str_contains($s, $this->ali->name) && str_contains($s, $this->abu->name));
        $this->visit($c, ['helpers' => [$this->abu->id]]); // double tap
        $this->assertSame(1, $c->visits()->count());

        foreach ([$this->ali, $this->abu] as $p) {
            $this->assertCount(1, $it = $this->items($p));
            $this->assertSame(['Inspection / Repair / Troubleshoot', 'Own', $m->unit_id, $c->number(), '', '1.00', 1, 'draft', '1.00'],
                [$it[0]->activity, $it[0]->owner_name, $it[0]->machine_id, $it[0]->issue_no, $it[0]->site, $it[0]->hours, (int) $it[0]->needs_review, $it[0]->status, $it[0]->day_hours]);
            $this->assertStringContainsString('Checked valve', $it[0]->description);
        }

        // A second visit the day before is one more activity; the call stays open and shows its first visit as attended.
        $this->visit($c, ['visited_at' => now()->subDay()->format('Y-m-d\TH:i'), 'work_done' => 'Looked at it'])->assertRedirect();
        $this->assertCount(2, $this->items($this->ali));
        $this->assertCount(1, $this->items($this->abu));
        $c->refresh();
        $this->assertFalse($c->closed);
        $this->assertSame(today()->subDay()->toDateString(), $c->attended_at->toDateString());
        $this->actingAs($this->ali)->get("/service/calls/{$c->id}")->assertOk()->assertSeeInOrder(['Visit 1', 'Looked at it', 'Visit 2', 'Checked valve'])->assertSee('helped by '.$this->abu->name);
        $this->get('/service/calls?q='.$m->unit_id)->assertSee('2 visits');

        // Closing with visits recorded adds nothing more, and a closed call takes no visits.
        $this->post("/service/calls/{$c->id}/close", ['closed_at' => now()->format('Y-m-d\TH:i'), 'service_remarks' => 'Fixed', 'chargeable' => '0'])->assertSessionHasNoErrors();
        $this->assertTrue($c->fresh()->closed);
        $this->assertCount(2, $this->items($this->ali));
        $this->visit($c)->assertNotFound();
        $this->get("/service/calls/{$c->id}")->assertOk()->assertDontSee('+ Add visit');
    }

    public function test_closing_records_the_visit_unless_none_was_needed(): void
    {
        $close = ['closed_at' => now()->format('Y-m-d\TH:i'), 'service_remarks' => 'Reset by phone', 'chargeable' => '0'];
        $c = $this->newCall($this->machine());
        $this->actingAs($this->ali)->post("/service/calls/{$c->id}/close", $close + ['visited' => '1'])->assertSessionHasErrors('attended_by');
        $this->post("/service/calls/{$c->id}/close", $close + ['visited' => '0'])->assertSessionHasNoErrors();
        $this->assertSame([0, 0], [$c->visits()->count(), count($this->items($this->ali))]);

        $c = $this->newCall($this->machine());
        $this->post("/service/calls/{$c->id}/close", $close + ['visited' => '1', 'attended_by' => $this->ali->name, 'helpers' => [$this->abu->id]])->assertSessionHasNoErrors();
        $c->refresh();
        $this->assertSame([true, 1, $this->ali->name], [$c->closed, $c->visits()->count(), $c->attended_by]);
        $this->assertCount(1, $this->items($this->abu));
    }

    public function test_owner_is_own_only_for_our_fleet(): void
    {
        $this->visit($this->newCall($this->machine('cross_rent')))->assertRedirect();
        $this->assertSame('', $this->items($this->ali)[0]->owner_name);
    }

    public function test_editing_a_visit_follows_through_until_reviewed(): void
    {
        $c = $this->newCall($this->machine());
        $this->visit($c, ['helpers' => [$this->abu->id]]);
        $v = $c->visits()->first();
        $url = "/service/calls/{$c->id}/visits/{$v->id}";
        $base = ['visited_at' => now()->subDay()->format('Y-m-d\TH:i'), 'attended_by' => $this->ali->name, 'work_done' => 'New valve'];

        // Ali reviews theirs; the edit then only changes Abu's.
        $mine = $this->items($this->ali)[0];
        $today = date('Y-m-d');
        $save = ['date' => $today, 'id' => $mine->id, 'activity' => $mine->activity, 'site' => 'iParc', 'owner' => 'Own', 'machine_id' => $mine->machine_id, 'hours' => 3, 'description' => 'Valve'];
        $this->api($this->ali, 'ts_item_save', ['site' => ''] + $save)->assertStatus(422);
        $this->api($this->ali, 'ts_item_save', $save)->assertOk();
        $this->assertSame([0, '3.00'], [(int) $this->items($this->ali)[0]->needs_review, $this->items($this->ali)[0]->day_hours]);

        $this->actingAs($this->ali)->put($url, $base + ['helpers' => [$this->abu->id]])->assertRedirect();
        $this->assertSame([$today, 'Valve'], [$this->items($this->ali)[0]->work_date, $this->items($this->ali)[0]->description]);
        $this->assertCount(1, $abu = $this->items($this->abu));
        $this->assertSame(today()->subDay()->toDateString(), $abu[0]->work_date);
        $this->assertStringContainsString('New valve', $abu[0]->description);
        $this->assertSame(1, DB::table('hr_timesheets')->where('user_id', $this->abu->id)->count()); // the emptied day is gone

        // Abu did not help after all, then the visit is removed: Ali's reviewed activity stays.
        $this->actingAs($this->ali)->put($url, $base)->assertRedirect();
        $this->assertCount(0, $this->items($this->abu));
        $this->delete($url)->assertRedirect();
        $this->assertSame([0, 1, null], [$c->visits()->count(), count($this->items($this->ali)), $c->fresh()->attended_at]);
    }

    public function test_sent_day_holds_the_activity_until_recalled(): void
    {
        $d = date('Y-m-d');
        $c = $this->newCall($this->machine());
        $this->visit($c, ['visited_at' => $d.'T00:01']);
        $this->api($this->ali, 'ts_submit', ['date' => $d])->assertOk();
        $this->visit($c, ['visited_at' => $d.'T00:02', 'work_done' => 'Second trip'])->assertSessionHas('status', fn ($s) => str_contains($s, 'Waiting on the timesheet page'));
        $this->assertCount(1, $this->items($this->ali));
        $day = fn () => collect($this->actingAs($this->ali)->getJson(route('hr.api', ['action' => 'week', 'start' => $d]))->assertOk()->json('days'))->firstWhere('date', $d);
        $this->assertStringContainsString('Second trip', $day()['held'][0]);
        $this->getJson(route('hr.api', 'today'))->assertOk()->assertJsonPath('held.n', 1)->assertJsonPath('review.n', 0);
        $this->api($this->ali, 'ts_held', ['date' => $d, 'do' => 'add'])->assertStatus(409);

        $this->api($this->ali, 'ts_recall', ['date' => $d])->assertOk();
        $this->assertSame([[], true, 2], [$day()['held'], $day()['ts']['items'][1]['review'], count($this->items($this->ali))]);
        $this->getJson(route('hr.api', 'today'))->assertJsonPath('held.n', 0)->assertJsonPath('review.n', 2);
    }

    public function test_late_day_is_only_started_by_the_person(): void
    {
        $old = date('Y-m-d', strtotime('-10 days'));
        $c = $this->newCall($this->machine());
        $this->visit($c, ['visited_at' => $old.'T09:00', 'helpers' => [$this->abu->id]]);
        $this->assertSame(0, DB::table('hr_timesheets')->whereIn('user_id', [$this->ali->id, $this->abu->id])->count());
        $this->api($this->ali, 'ts_held', ['date' => $old, 'do' => 'add'])->assertStatus(422)->assertJson(['needs_late' => true]);
        $this->api($this->ali, 'ts_held', ['date' => $old, 'do' => 'add', 'late' => 1])->assertOk();
        $this->assertCount(1, $this->items($this->ali));
        $this->assertSame($d = date('Y-m-d'), DB::table('hr_timesheets')->where('user_id', $this->ali->id)->value('late_on'));

        // "Not needed" keeps it off, also when the visit is saved again.
        $this->api($this->abu, 'ts_held', ['date' => $old, 'do' => 'drop'])->assertOk();
        $v = $c->visits()->first();
        $this->actingAs($this->ali)->put("/service/calls/{$c->id}/visits/{$v->id}", ['visited_at' => $d.'T00:01', 'attended_by' => $this->ali->name, 'helpers' => [$this->abu->id]]);
        $this->assertCount(0, $this->items($this->abu));
    }

    public function test_people_outside_hr_and_old_visits_are_left_out(): void
    {
        $out = $this->person('Outside', false);
        $c = $this->newCall($this->machine());
        $this->visit($c, ['attended_by' => 'Kanamoto technician', 'helpers' => [$out->id, $this->abu->id]])
            ->assertSessionHas('status', fn ($s) => str_contains($s, 'Kanamoto technician and '.$out->name.' (not in the HR list)'));
        $this->assertSame([1, 0], [count($this->items($this->abu)), count($this->items($out))]);

        $old = ServiceVisit::create(['call_id' => $c->id, 'visited_at' => now()->startOfDay(), 'attended_by' => $this->ali->name]);
        $this->actingAs($this->ali)->put("/service/calls/{$c->id}/visits/{$old->id}", ['visited_at' => now()->startOfDay()->format('Y-m-d\TH:i'), 'attended_by' => $this->ali->name, 'work_done' => 'x']);
        $this->assertSame(['x', 0], [$old->fresh()->work_done, count($this->items($this->ali))]);
    }

    private function newTask(): ServiceTask
    {
        return ServiceTask::create(['machine_id' => $this->machine()->id, 'item' => 'Replace hose', 'done' => false, 'added_at' => now()]);
    }

    public function test_workshop_task_takes_an_attendance_each_day_until_done(): void
    {
        $t = $this->newTask();
        $url = "/service/tasks/{$t->id}";
        $day1 = ['visited_at' => now()->subDay()->format('Y-m-d').'T09:00', 'attended_by' => $this->ali->name, 'work_done' => 'Removed old hose', 'helpers' => [$this->abu->id]];
        $this->actingAs($this->ali)->post("$url/visits", $day1)->assertRedirect($url)->assertSessionHas('status', fn ($s) => str_contains($s, $this->abu->name));
        $this->post("$url/visits", $day1); // double tap
        $this->post("$url/visits", ['visited_at' => now()->format('Y-m-d').'T00:00', 'attended_by' => $this->ali->name, 'work_done' => 'Fitted new hose']);
        $this->assertFalse($t->fresh()->done);
        $this->get($url)->assertOk()->assertSee('Attendance 2')->assertSee('helped by '.$this->abu->name)->assertDontSee('No attendance needed');
        $this->get('/service/tasks?machine='.$t->machine_id)->assertOk()->assertSee('2 attendances');

        $it = $this->items($this->ali);
        $this->assertSame([[now()->subDay()->toDateString(), 'Workshop task: Replace hose. Removed old hose', 'Own'], [now()->toDateString(), 'Workshop task: Replace hose. Fitted new hose', 'Own']],
            array_map(fn ($i) => [$i->work_date, $i->description, $i->owner_name], $it));
        $this->assertCount(1, $this->items($this->abu));

        // Done: the attendances say it all, nothing more is added, and they can no longer be changed.
        $v = $t->visits()->first();
        $this->post("$url/done", ['note' => 'Tested OK', 'helpers' => [$this->abu->id]])->assertRedirect();
        $this->assertSame([true, 2, 2, 1], [$t->fresh()->done, $t->visits()->count(), count($this->items($this->ali)), count($this->items($this->abu))]);
        $this->post("$url/visits", $day1)->assertNotFound();
        $this->put("$url/visits/{$v->id}", $day1)->assertNotFound();

        // Reopened: a correction and a removal follow through to what nobody has reviewed.
        $this->post("$url/done");
        $this->put("$url/visits/{$v->id}", ['helpers' => []] + $day1)->assertRedirect();
        $this->assertCount(0, $this->items($this->abu));
        $this->delete("$url/visits/{$v->id}")->assertRedirect();
        $this->assertCount(1, $this->items($this->ali));
        $this->put($url, ['machine_id' => $t->machine_id, 'item' => 'Replace hydraulic hose'])->assertRedirect();
        $this->assertSame('Workshop task: Replace hydraulic hose. Fitted new hose', $this->items($this->ali)[0]->description);
    }

    public function test_attendances_stay_with_their_own_task(): void
    {
        [$a, $b] = [$this->newTask(), $this->newTask()];
        $c = $this->newCall($this->machine());
        $this->visit($c);
        $in = ['visited_at' => now()->format('Y-m-d').'T00:00', 'attended_by' => $this->ali->name];
        $this->post("/service/tasks/{$a->id}/visits", $in)->assertRedirect();
        $v = $a->visits()->first();
        $this->put("/service/tasks/{$b->id}/visits/{$v->id}", $in)->assertNotFound();
        $this->delete("/service/calls/{$c->id}/visits/{$v->id}")->assertNotFound();
        $this->delete("/service/tasks/{$a->id}/visits/{$c->visits()->first()->id}")->assertNotFound();
        $this->post("/service/tasks/{$a->id}/visits", ['visited_at' => now()->addDays(2)->format('Y-m-d\TH:i')] + $in)
            ->assertSessionHasErrors(['visited_at' => 'An attendance cannot be in the future.']);
    }

    public function test_task_done_without_an_attendance_records_one(): void
    {
        $t = $this->newTask();
        $url = "/service/tasks/{$t->id}/done";
        $this->actingAs($this->ali)->post($url, ['visited' => '1', 'attended_by' => $this->ali->name, 'helpers' => [$this->abu->id]])->assertRedirect();
        $this->post($url); // reopened
        $this->post($url)->assertRedirect(); // done again
        $this->assertSame(1, $t->visits()->count());
        $this->assertCount(1, $it = $this->items($this->ali));
        $this->assertSame('Workshop task: Replace hose', $it[0]->description);
        $this->assertCount(1, $this->items($this->abu));

        $none = $this->newTask();
        $this->post("/service/tasks/{$none->id}/done", ['visited' => '0', 'attended_by' => $this->ali->name])->assertRedirect();
        $this->assertSame([true, 0], [$none->fresh()->done, $none->visits()->count()]);
        $this->assertCount(1, $this->items($this->ali));
    }

    public function test_who_helped_lists_only_service_staff(): void
    {
        $boss = $this->person('Boss');
        $boss->forceFill(['role' => 'admin'])->save();
        $gone = $this->person('Gone');
        $gone->forceFill(['active' => false])->save();
        $box = fn (Staff $s) => 'data-name="'.$s->name.'"';
        $c = $this->newCall($this->machine());
        $r = InspectionReport::create(['report_no' => 'PM-S-'.uniqid(), 'kind' => 'pm', 'machine_id' => $c->machine_id, 'machine_type' => 'scissor_lift', 'status' => 'draft', 'report_date' => today()]);
        foreach (["/service/calls/{$c->id}", '/service/tasks/'.$this->newTask()->id, "/service/reports/{$r->id}/edit"] as $url) {
            $this->actingAs($this->ali)->get($url)->assertOk()->assertSee($box($this->abu), false)->assertDontSee($box($boss), false)->assertDontSee($box($gone), false)
                ->assertSee('<option value="'.$boss->name.'">', false); // still suggested as the person who did the work
        }
        // Someone ticked before the list was narrowed stays on that visit.
        $this->visit($c, ['helpers' => [$boss->id]]);
        $this->get("/service/calls/{$c->id}")->assertSee($box($boss), false);
    }

    public function test_completed_reports_add_service_pdi_once(): void
    {
        $m = $this->machine();
        $post = function (string $action, array $more = []) use ($m) {
            $sections = Checklists::forReport('scissor_lift', 'pdi', null, 'DC');
            $ans = [];
            foreach ($sections as $s => $items) {
                foreach ($items as $it) {
                    if ($it['type'] !== 'tire') {
                        $ans["$s-{$it['idx']}"] = 'pass';
                    }
                }
            }

            return $more + ['action' => $action, 'kind' => 'pdi', 'machine_id' => $m->id, 'report_date' => now()->format('Y-m-d\TH:i'), 'hourmeter' => 100, 'power_type' => 'DC',
                'checks' => array_fill(0, 8, 'Yes'), 'ans' => $ans, 'tire_type' => 'Solid', 'inspected_by_name' => $this->ali->name, 'helpers' => [$this->abu->id],
                'inspected_signature' => 'data:image/png;base64,'.base64_encode(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='))];
        };
        $this->actingAs($this->ali)->post('/service/reports', $post('draft'))->assertRedirect();
        $r = InspectionReport::latest('id')->first();
        $this->assertCount(0, $this->items($this->ali));
        $this->put("/service/reports/{$r->id}", $post('complete'))->assertSessionHas('completed')->assertSessionHas('status', fn ($s) => str_contains((string) $s, 'Added to the timesheet of'));
        foreach ([$this->ali, $this->abu] as $p) {
            $it = $this->items($p);
            $this->assertSame([1, 'Service / PDI', 'Own', 'Pre-delivery inspection, '.$r->report_no], [count($it), $it[0]->activity, $it[0]->owner_name, $it[0]->description]);
        }
        $this->get("/service/reports/{$r->id}")->assertOk()->assertSee('Helped by');

        // Ali removes theirs; reopening and completing again does not bring it back or double Abu's.
        $this->api($this->ali, 'ts_item_del', ['id' => $this->items($this->ali)[0]->id])->assertOk();
        $r->refresh()->update(['status' => 'draft']);
        $this->actingAs($this->ali)->put("/service/reports/{$r->id}", $post('complete'))->assertSessionHas('completed');
        $this->assertSame([0, 1], [count($this->items($this->ali)), count($this->items($this->abu))]);

        // A report completed before this feature existed stays off the timesheets when it is completed again.
        DB::table('hr_auto_entries')->where('source', 'report')->where('source_id', $r->id)->delete();
        DB::table('hr_timesheets')->where('user_id', $this->abu->id)->delete();
        $r->refresh()->update(['status' => 'draft']);
        $this->put("/service/reports/{$r->id}", $post('complete'))->assertSessionHas('completed');
        $this->assertCount(0, $this->items($this->abu));
    }

    public function test_client_machine_and_other_reports(): void
    {
        $base = ['report_no' => 'PM-T-'.uniqid(), 'machine_type' => 'boom_lift', 'status' => 'completed', 'report_date' => now(), 'inspected_by_name' => $this->ali->name];
        $r = InspectionReport::create($base + ['kind' => 'receiving', 'client_machine' => true, 'client_model' => 'Z-45', 'client_serial_no' => 'SN9']);
        \App\Hr\AutoEntries::report($r);
        $this->assertSame(['', 'Z-45 SN9'], [$this->items($this->ali)[0]->owner_name, $this->items($this->ali)[0]->machine_id]);
        $o = InspectionReport::create(['report_no' => 'PM-T-'.uniqid(), 'kind' => 'others'] + $base);
        $this->assertSame('', \App\Hr\AutoEntries::report($o));
        $this->assertCount(1, $this->items($this->ali));
    }

    public function test_nothing_is_added_for_people_who_do_not_submit_timesheets(): void
    {
        DB::table('hr_profiles')->where('staff_id', $this->ali->id)->update(['needs_timesheet' => false]);
        $c = $this->newCall($this->machine());
        $this->visit($c, ['helpers' => [$this->abu->id]])->assertRedirect()
            ->assertSessionHas('status', fn ($s) => str_contains($s, $this->abu->name) && ! str_contains($s, $this->ali->name));

        $this->assertCount(0, $this->items($this->ali));
        $this->assertCount(1, $this->items($this->abu));
        $this->assertSame(0, DB::table('hr_auto_entries')->where('user_id', $this->ali->id)->count());
    }
}
