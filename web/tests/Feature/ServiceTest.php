<?php

namespace Tests\Feature;

use App\Models\InspectionReport;
use App\Models\Machine;
use App\Models\RentalJob;
use App\Models\ServiceCall;
use App\Models\ServiceTask;
use App\Models\Staff;
use App\Support\Availability;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ServiceTest extends TestCase
{
    use DatabaseTransactions;

    private function person(string $role): Staff
    {
        return Staff::forceCreate(['name' => 'T '.$role.uniqid(), 'email' => $role.uniqid().'@equip-inc.com', 'role' => $role, 'active' => true, 'must_change_password' => false]);
    }

    private function machine(): Machine
    {
        $m = Machine::forceCreate(['unit_id' => 'SV-'.uniqid(), 'model' => 'GS-1930', 'machine_type' => 'scissor_lift', 'ownership' => 'own_fleet', 'in_fleet' => true]);
        // A fresh PDI: rental ready (update-60).
        DB::table('inspection_reports')->insert(['report_no' => 'PDI-T-'.uniqid(), 'machine_id' => $m->id, 'machine_type' => 'scissor_lift',
            'kind' => 'pdi', 'status' => 'completed', 'report_date' => now()]);

        return $m;
    }

    public function test_service_pages_render(): void
    {
        $svc = $this->person('service');
        foreach (['/service', '/service/calls', '/service/calls?tab=closed', '/service/calls?tab=stale', '/service/calls?tab=all&sort=unit&dir=desc', '/service/calls/new',
            '/service/tasks', '/service/tasks?tab=done', '/service/due', '/service/due?tab=soon', '/service/due?tab=all', '/service/reports', '/service/reports?kind=pm&type=boom_lift&q=PM',
            '/service/reports?sort=date&dir=asc', '/service/pma', '/service/pma?tab=near&owner=cross_rent', '/service/pma?tab=all&q=EB', '/service/due?tab=due',
            '/service/new', '/service/reports/new?kind=pm', '/service/reports/new?kind=receiving'] as $url) {
            $this->actingAs($svc)->get($url)->assertOk();
        }
        $r = InspectionReport::live()->whereNotNull('general_checks')->first();
        if ($r) {
            $this->actingAs($svc)->get("/service/reports/{$r->id}")->assertOk()->assertSee($r->report_no);
        }
        // View only: can look and log a call, not work on it.
        $view = $this->person('view_only');
        DB::table('staff_access')->insert(['staff_id' => $view->id, 'module' => 'service', 'level' => 'view']);
        $this->actingAs($view)->get('/service/calls')->assertOk()->assertSee('+ Service call');
        $this->actingAs($view)->get('/service/calls/new')->assertOk();
    }

    /** zul 29 Dec (update-135): everyone can add a service call. Everything after that still needs Service access. */
    public function test_anyone_can_add_a_service_call(): void
    {
        $m = $this->machine();
        $job = RentalJob::forceCreate(['machine_id' => $m->id, 'client_id' => DB::table('clients')->value('id'), 'status' => 'confirmed', 'rental_type' => 'monthly', 'rate' => 1000,
            'start_date' => today()->subDays(5), 'end_date' => today()->addDays(20), 'created_at' => now()]);
        $other = ServiceCall::create(['job_id' => $job->id, 'machine_id' => $m->id, 'reported_at' => now(), 'issue' => 'Someone else reported this', 'closed' => false]);
        $person = function (array $levels) {
            $s = $this->person('view_only');
            foreach (['rental', 'move', 'service', 'accounts', 'back_charge', 'master', 'reports'] as $mod) {
                DB::table('staff_access')->insert(['staff_id' => $s->id, 'module' => $mod, 'level' => $levels[$mod] ?? 'none']);
            }

            return $s;
        };
        $log = function (Staff $who, string $issue) use ($m) {
            $this->flushSession();
            $res = $this->actingAs($who)->post('/service/calls', ['machine_id' => $m->id, 'reported_at' => now()->format('Y-m-d\TH:i'), 'issue' => $issue]);

            return [$res, ServiceCall::latest('id')->first()];
        };

        // Service View: opens the call, may add photos of the problem to the call just logged, and nothing more.
        $view = $person(['service' => 'view']);
        [$res, $call] = $log($view, 'Viewer call');
        $res->assertRedirect("/service/calls/{$call->id}");
        $this->assertSame([$job->id, $view->name], [$call->job_id, $call->reported_by]);
        $this->get("/service/calls/{$call->id}")->assertOk()->assertSee('data-photo-box="before"  data-url=', false)->assertDontSee('data-photo-box="after"  data-url=', false)->assertDontSee('Close call');
        $photo = fn ($c, $slot) => $this->postJson("/service/calls/{$c->id}/photos", ['slot' => $slot, 'photo' => \Illuminate\Http\UploadedFile::fake()->image('p.jpg')]);
        $this->assertNotSame(403, $photo($call, 'before')->status());
        $photo($call, 'after')->assertForbidden();
        $photo($other, 'before')->assertForbidden();
        $this->get("/service/calls/{$other->id}")->assertOk()->assertDontSee('data-url=', false);
        $this->post("/service/calls/{$call->id}/close")->assertForbidden();
        $this->get("/service/calls/{$call->id}/edit")->assertForbidden();
        $call->update(['closed' => true]);
        $photo($call, 'before')->assertForbidden();

        // No Service access: back to the job, the machine, or a fresh form. The calls themselves stay closed.
        $sales = $person(['rental' => 'view']);
        $this->actingAs($sales)->get("/rental/{$job->id}")->assertOk()->assertSee('+ Service call')->assertDontSee('Someone else reported this');
        $this->get('/service/calls/new?job='.$job->id)->assertOk()->assertSee('value="'.$m->id.'" selected', false);
        [$res, $call] = $log($sales, 'Sales call');
        $res->assertRedirect("/rental/{$job->id}");
        $this->get("/rental/{$job->id}")->assertSee($call->number().' logged.');
        $this->get("/service/calls/{$call->id}")->assertForbidden();
        $photo($call, 'before')->assertForbidden();
        $log($person(['master' => 'view']), 'Fleet call')[0]->assertRedirect("/fleet/{$m->id}");

        $none = $person([]);
        $this->actingAs($none)->get('/services')->assertOk()->assertSee('Add Service Call')->assertDontSee('PM due');
        [$res, $call] = $log($none, 'Call from nobody');
        $res->assertRedirect('/service/calls/new');
        $this->get('/service/calls/new')->assertOk()->assertSee($call->number().' logged.');
        $this->assertSame('Call from nobody', $call->issue);
        $this->get('/service/calls')->assertForbidden();
    }

    public function test_guest_cannot_add_a_service_call(): void
    {
        $this->get('/service/calls/new')->assertRedirect('/login');
        $this->post('/service/calls', ['issue' => 'x'])->assertRedirect('/login');
    }

    public function test_service_home_has_one_reports_tile(): void
    {
        $html = $this->actingAs($this->person('service'))->get('/service')->assertOk()->getContent();
        preg_match_all('#<a href="([^"]*)" class="tile tint">.*?</i>([^<]*)</a>#s', $html, $m);
        $this->assertSame(['Service calls', 'Workshop tasks', 'Service Due', 'Reports', 'PMA'], $m[2]);
        $this->assertStringEndsWith('/service/reports?kind=all', $m[1][3]);
    }

    public function test_call_logged_attended_and_closed_with_charge(): void
    {
        $svc = $this->person('service');
        $m = $this->machine();
        $job = RentalJob::forceCreate(['machine_id' => $m->id, 'client_id' => DB::table('clients')->value('id'), 'status' => 'confirmed', 'rental_type' => 'monthly', 'rate' => 1000,
            'start_date' => today()->subDays(5), 'end_date' => today()->addDays(20), 'created_at' => now()]);

        $this->actingAs($svc)->get('/service/calls/new?job='.$job->id)->assertOk()->assertSee('value="'.$m->id.'" selected', false);
        $this->actingAs($svc)->post('/service/calls', ['machine_id' => $m->id, 'reported_at' => now()->format('Y-m-d\TH:i')])->assertSessionHasErrors('issue');
        $this->actingAs($svc)->post('/service/calls', ['machine_id' => $m->id, 'reported_at' => now()->format('Y-m-d\TH:i'), 'issue' => 'Platform not lifting', 'category' => 'Hydraulic Components'])->assertRedirect();
        $call = ServiceCall::latest('id')->first();
        $this->assertSame($job->id, $call->job_id);
        $this->assertSame('new', $call->state());
        $this->actingAs($svc)->get('/service/calls')->assertSee($call->number())->assertSee('Platform not lifting');
        $this->actingAs($svc)->get("/rental/{$job->id}")->assertSee($call->number());

        $this->actingAs($svc)->post("/service/calls/{$call->id}/visits", ['visited_at' => now()->format('Y-m-d\TH:i'), 'attended_by' => 'Amri'])->assertRedirect();
        $this->assertSame('attended', $call->fresh()->state());
        $this->actingAs($svc)->post("/service/calls/{$call->id}/close", ['closed_at' => now()->format('Y-m-d\TH:i'), 'service_remarks' => 'Hose replaced', 'chargeable' => '1'])
            ->assertSessionHasErrors('amount_to_charge');
        $this->actingAs($svc)->post("/service/calls/{$call->id}/close", ['closed_at' => now()->format('Y-m-d\TH:i'), 'service_remarks' => 'Hose replaced', 'chargeable' => '1', 'amount_to_charge' => '350'])->assertRedirect();
        $call->refresh();
        $this->assertTrue($call->closed);
        $this->assertSame(350.0, $call->amount_to_charge);
        $this->actingAs($svc)->get("/service/calls/{$call->id}")->assertDontSee('350.00')->assertSee('Reopen'); // the amount needs Accounts access (update-105)
        $this->actingAs($svc)->post("/service/calls/{$call->id}/reopen")->assertRedirect();
        $this->assertFalse($call->fresh()->closed);
    }

    public function test_old_glide_calls_are_kept_apart_from_open(): void
    {
        $svc = $this->person('service');
        $m = $this->machine();
        $old = ServiceCall::create(['machine_id' => $m->id, 'reported_at' => now()->subDays(200), 'issue' => 'OLD-'.uniqid(), 'closed' => false]);
        $new = ServiceCall::create(['machine_id' => $m->id, 'reported_at' => now()->subDays(2), 'issue' => 'NEW-'.uniqid(), 'closed' => false]);
        $this->actingAs($svc)->get('/service/calls?q='.$m->unit_id)->assertSee($new->issue)->assertDontSee($old->issue);
        $this->actingAs($svc)->get('/service/calls?tab=stale&q='.$m->unit_id)->assertSee($old->issue)->assertSee('Not closed in Glide');
    }

    public function test_workshop_task_puts_machine_in_service_until_done(): void
    {
        $svc = $this->person('service');
        $m = $this->machine();
        $state = fn () => Availability::check(CarbonImmutable::today(), CarbonImmutable::today(), null, $m->unit_id)->first()?->state;
        $this->assertSame('ready', $state());
        $this->actingAs($svc)->post('/service/tasks', ['machine_id' => $m->id, 'item' => 'Replace battery'])->assertRedirect();
        $task = ServiceTask::latest('id')->first();
        $this->assertSame('service', $state());
        $this->actingAs($svc)->get('/service/tasks?q='.$m->unit_id)->assertSee('Replace battery');
        $this->actingAs($svc)->post("/service/tasks/{$task->id}/done")->assertRedirect();
        $this->assertTrue($task->fresh()->done);
        $this->assertSame('ready', $state());
    }

    public function test_workshop_task_opens_and_takes_updates(): void
    {
        $svc = $this->person('service');
        $other = $this->person('service');
        $viewer = $this->person('sales');
        $m = $this->machine();
        $m2 = $this->machine();
        $this->actingAs($svc)->post('/service/tasks', ['machine_id' => $m->id, 'item' => 'Check boom hose leak'])
            ->assertRedirect();
        $task = ServiceTask::latest('id')->first();
        $page = "/service/tasks/{$task->id}";
        $this->actingAs($svc)->get('/service/tasks')->assertSee($page, false)->assertSee('/service/tasks/new', false)->assertDontSee('Add a task');
        $this->actingAs($svc)->get('/service/tasks/new?machine='.$m->id)->assertOk()->assertSee('New workshop task');
        $this->actingAs($viewer)->get('/service/tasks/new')->assertForbidden();
        // Machine filter and sorting.
        $this->actingAs($svc)->get('/service/tasks?machine='.$m->id)->assertSee('Check boom hose leak')->assertSee('Open <b>1</b>', false);
        $this->actingAs($svc)->get('/service/tasks?machine='.$m2->id)->assertDontSee('Check boom hose leak');
        foreach (['unit', 'task', 'job', 'added', 'target'] as $k) {
            $this->actingAs($svc)->get("/service/tasks?sort=$k&dir=desc")->assertOk();
            $this->actingAs($svc)->get("/service/tasks?tab=done&sort=$k&dir=asc")->assertOk();
        }
        $this->actingAs($svc)->get($page)->assertOk()->assertSee('Check boom hose leak')->assertSee('No updates yet')->assertSee('Edit task');

        // Edit the task itself.
        $this->actingAs($svc)->put($page, ['machine_id' => $m2->id, 'item' => 'Replace boom hose', 'description' => 'Leak at fitting', 'target_date' => '2026-12-31'])
            ->assertRedirect($page);
        $task->refresh();
        $this->assertSame('Replace boom hose', $task->item);
        $this->assertSame($m2->id, (int) $task->machine_id);
        $this->assertSame('2026-12-31', $task->target_date->toDateString());

        // Updates: a note is needed when there is no photo; newest first; list shows the latest.
        $this->actingAs($svc)->post("$page/updates", ['note' => ''])->assertSessionHasErrors('note');
        $this->actingAs($svc)->post("$page/updates", ['note' => 'Hose ordered from supplier'])->assertRedirect($page);
        $this->travel(1)->minutes();
        $this->actingAs($other)->post("$page/updates", ['note' => 'Hose arrived'])->assertRedirect($page);
        $this->actingAs($svc)->get($page)->assertSeeInOrder(['Hose arrived', 'Hose ordered from supplier']);
        $this->actingAs($svc)->get('/service/tasks?q='.$m2->unit_id)->assertSee('2 updates')->assertSee('Hose arrived');

        // Only the writer (or an admin) changes an update.
        $mine = $task->updates()->where('note', 'Hose ordered from supplier')->first();
        $this->actingAs($other)->put("$page/updates/{$mine->id}", ['note' => 'x'])->assertForbidden();
        $this->actingAs($svc)->put("$page/updates/{$mine->id}", ['note' => 'Hose ordered (Hydraulic Sdn Bhd)'])->assertRedirect($page);
        $this->assertSame('Hose ordered (Hydraulic Sdn Bhd)', $mine->fresh()->note);
        $this->actingAs($svc)->delete("$page/updates/{$mine->id}")->assertRedirect($page);
        $this->assertSame(1, $task->updates()->count());

        // View-only people can open it but not change it.
        $this->actingAs($viewer)->get($page)->assertOk()->assertSee('Hose arrived')->assertDontSee('Add an update')->assertDontSee('Edit task');
        $this->actingAs($viewer)->post("$page/updates", ['note' => 'x'])->assertForbidden();

        // Photos need Drive; without it the update is refused with a clear message.
        $this->actingAs($svc)->post("$page/updates", ['note' => 'pic', 'photos' => [\Illuminate\Http\UploadedFile::fake()->image('a.jpg')]])
            ->assertSessionHasErrors('photos');

        // Mark done with a closing note, then reopen.
        $this->actingAs($svc)->post("/service/tasks/{$task->id}/done", ['note' => 'Hose replaced, tested OK'])->assertRedirect();
        $this->assertTrue($task->fresh()->done);
        $this->actingAs($svc)->get($page)->assertSee('Done: Hose replaced, tested OK')->assertSee('Reopen task');
        $this->actingAs($svc)->post("/service/tasks/{$task->id}/done")->assertRedirect();
        $this->assertFalse($task->fresh()->done);

        // Delete hides it.
        $this->actingAs($svc)->delete($page)->assertRedirect('/service/tasks');
        $this->actingAs($svc)->get($page)->assertNotFound();
    }

    public function test_service_bar_and_new_pm_report(): void
    {
        $svc = $this->person('service');
        $m = $this->machine();
        $m->update(['machine_type' => 'boom_lift', 'current_hourmeter' => 100, 'pma_expiry' => today()->addDays(60)]);
        // Inside Service the bottom bar is the service bar.
        $this->actingAs($svc)->get('/service/calls')->assertSee('aria-label="Service"', false)->assertSee('+PM')->assertSee('Service Due');
        $this->actingAs($svc)->get('/rental')->assertDontSee('aria-label="Service"', false);
        // PMA: 60 days left counts as expiring (within 90 days).
        $this->actingAs($svc)->get('/service/pma?tab=near&q='.$m->unit_id)->assertSee('<strong>'.$m->unit_id.'</strong>', false)->assertSee('in 60 days');
        // New PM report: saved as a draft first, numbered after the last PM-B.
        $last = (int) DB::table('inspection_reports')->where('report_no', 'like', 'PM-B-%')->selectRaw('max(cast(substring(report_no, 6) as unsigned)) n')->value('n');
        $this->actingAs($svc)->post('/service/reports', ['kind' => 'pm', 'machine_id' => $m->id, 'report_date' => now()->format('Y-m-d\TH:i'), 'hourmeter' => '150.5',
            'inspection_type' => 'First Quarterly / Every 250 Hours', 'checks' => [0 => 'Yes', 1 => 'No'], 'parts' => ['V-Belt'], 'parts_other' => "Hose", 'inspected_by_name' => 'Zaw'])->assertRedirect();
        $r = InspectionReport::latest('id')->first();
        $this->assertSame('PM-B-'.str_pad((string) ($last + 1), 4, '0', STR_PAD_LEFT), $r->report_no);
        $this->assertSame('draft', $r->status);
        $this->assertSame(['General Items Available' => 'Yes', 'Machine walkabout with customer' => 'No'], $r->general_checks);
        $this->assertSame(150.5, (float) $m->fresh()->current_hourmeter);
        $this->actingAs($svc)->get("/service/reports/{$r->id}")->assertSee($r->report_no)->assertSee('Others: Hose')->assertSee('Draft');
        // A draft doesn't count for Service Due; completing it does.
        $this->assertNull(DB::table('machine_service_due')->where('machine_id', $m->id)->value('next_pm_due'));
        $r->update(['status' => 'completed', 'completed_at' => now()]);
        $this->assertSame(today()->addMonths(3)->toDateString(), DB::table('machine_service_due')->where('machine_id', $m->id)->value('next_pm_due'));
    }
}
