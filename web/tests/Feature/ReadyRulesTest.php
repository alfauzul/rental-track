<?php

namespace Tests\Feature;

use App\Models\InspectionReport;
use App\Models\Machine;
use App\Models\Movement;
use App\Models\RentalJob;
use App\Models\ServiceCall;
use App\Models\ServiceTask;
use App\Models\Staff;
use App\Support\Availability;
use App\Support\ReadyRules;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Settings > Service: which conditions hold a machine back from Rental ready, and their periods (update-112). */
class ReadyRulesTest extends TestCase
{
    use DatabaseTransactions;

    private const ALL_ON = ['demob' => 1, 'task' => 1, 'ri' => 1, 'pdi' => 1, 'pm' => 1];

    protected function setUp(): void
    {
        parent::setUp();
        Settings::flush();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Settings::flush();
    }

    private function admin(string $role = 'admin'): Staff
    {
        return Staff::forceCreate(['name' => 'A '.uniqid(), 'email' => 'a'.uniqid().'@equip-inc.com', 'role' => $role, 'active' => true, 'must_change_password' => false]);
    }

    /** An own fleet machine that is Rental ready: PM and PDI done. */
    private function machine(int $pdiDaysAgo = 1): Machine
    {
        $m = Machine::forceCreate(['unit_id' => 'RR-'.uniqid(), 'model' => 'Z-45/25J', 'machine_type' => 'boom_lift', 'ownership' => 'own_fleet', 'in_fleet' => true]);
        $this->report($m, 'pm', now()->subDays(40));
        $this->report($m, 'pdi', now()->subDays($pdiDaysAgo));

        return $m;
    }

    private function report(Machine $m, string $kind, $at): void
    {
        InspectionReport::forceCreate(['report_no' => 'T-'.uniqid(), 'machine_id' => $m->id, 'machine_type' => 'boom_lift', 'kind' => $kind,
            'status' => 'completed', 'report_date' => $at, 'inspection_type' => $kind === 'pm' ? 'First Quarterly / Every 250 Hours' : null]);
    }

    /** [state, block] today */
    private function today(Machine $m): array
    {
        $r = Availability::check(CarbonImmutable::today(), CarbonImmutable::today(), null, $m->unit_id)->first();

        return [$r->state, $r->block];
    }

    private function saveRules(array $on, $pdiDays = 7, $pmMonths = 3)
    {
        return $this->post('/settings/service', ['on' => array_filter($on), 'pdi_days' => $pdiDays, 'pm_months' => $pmMonths]);
    }

    public function test_only_admins_open_it_and_saving_nothing_new_changes_nothing(): void
    {
        $this->actingAs($this->admin('service'))->get('/settings/service')->assertForbidden();
        $this->saveRules([])->assertForbidden();

        $this->actingAs($this->admin())->get('/settings/service')->assertOk()->assertSee('Pre-delivery inspection (PDI)')->assertSee('value="7"', false);
        $this->saveRules(self::ALL_ON)->assertRedirect('/settings/service')->assertSessionHas('status', 'Nothing was changed.');
        $this->assertTrue(ReadyRules::on('demob'));
        $this->assertFalse(ReadyRules::on('call'));
    }

    public function test_pdi_period_and_switches(): void
    {
        $this->actingAs($this->admin());
        $m = $this->machine(10);
        $this->assertSame(['service', 'pdi'], $this->today($m));
        $this->get('/settings/service')->assertSee($m->unit_id);

        $this->saveRules(self::ALL_ON, 14)->assertSessionHas('status', 'Saved. PDI valid for: 7 days to 14 days.');
        $this->assertSame(['ready', null], $this->today($m));
        $this->assertDatabaseHas('hr_audit_log', ['action' => 'ready_rules', 'detail' => 'PDI valid for: 7 days to 14 days']);

        $this->saveRules(self::ALL_ON, 9);
        $this->get('/fleet/'.$m->id)->assertSee('PDI older than 9 days');
        $this->get('/service/reports?kind=pdi')->assertSee('Last PDI over 9 days old')->assertSee('A PDI older than 9 days has to be done again.');

        $this->saveRules(self::ALL_ON, ''); // does not expire
        $this->assertNull(ReadyRules::pdiDays());
        $this->assertSame('ready', $this->today($m)[0]);

        // After a DEMOB: RI, then PDI. Each can be left out.
        Movement::create(['machine_id' => $m->id, 'kind' => 'demob', 'status' => 'done', 'planned_date' => now(), 'done_at' => now()]);
        $this->assertSame(['service', 'ri'], $this->today($m));
        $this->saveRules(['ri' => 0] + self::ALL_ON);
        $this->assertSame(['service', 'pdi'], $this->today($m));
        $this->get('/service')->assertOk();
        $this->saveRules(['ri' => 0, 'pdi' => 0] + self::ALL_ON);
        $this->assertSame(['ready', null], $this->today($m));
        $this->saveRules(['pdi' => 0] + self::ALL_ON);
        $this->get('/service')->assertSee('until its receiving inspection is completed');
        $this->report($m, 'receiving', now());
        $this->assertSame(['ready', null], $this->today($m));

        $this->saveRules(self::ALL_ON, 0)->assertSessionHasErrors('pdi_days');
        $this->saveRules(self::ALL_ON, 7, 25)->assertSessionHasErrors('pm_months');
        $this->saveRules(self::ALL_ON, 7, '')->assertSessionHasErrors('pm_months');
    }

    public function test_pm_months_move_the_due_date_and_pm_can_stop_holding(): void
    {
        $this->actingAs($this->admin());
        $m = $this->machine();
        $due = fn () => DB::table('machine_service_due')->where('machine_id', $m->id)->first();
        $this->assertSame(now()->subDays(40)->addMonthsNoOverflow(3)->toDateString(), $due()->next_pm_due);

        $this->saveRules(self::ALL_ON, 7, 1)->assertSessionHas('status', 'Saved. PM due every: 3 months to 1 month.');
        $this->assertSame(now()->subDays(40)->addMonthsNoOverflow(1)->toDateString(), $due()->next_pm_due);
        $this->assertSame(['service', 'pm'], $this->today($m));
        $this->get('/service/due')->assertSee('next PM = 1 month after')->assertSee($m->unit_id);

        $this->saveRules(['pm' => 0] + self::ALL_ON, 7, 1);
        $this->assertSame(['ready', null], $this->today($m));
        $this->get('/fleet/'.$m->id)->assertSee('PM overdue');

        // Before the SQL of update-112: the months cannot be changed, the rest can.
        DB::table('app_settings')->where('name', ReadyRules::PM_SETTING)->delete();
        Settings::flush();
        $this->get('/settings/service')->assertOk()->assertSee('first run the SQL file');
        $this->post('/settings/service', ['on' => self::ALL_ON, 'pdi_days' => 8])->assertSessionHasNoErrors()->assertSessionHas('status', 'Saved. PM overdue: on. PDI valid for: 7 days to 8 days.');
        $this->assertSame(now()->subDays(40)->addMonthsNoOverflow(3)->toDateString(), $due()->next_pm_due);
    }

    public function test_open_work_and_demob_not_done(): void
    {
        $this->actingAs($this->admin());
        $m = $this->machine();
        $call = ServiceCall::create(['machine_id' => $m->id, 'issue' => 'Leak', 'reported_at' => now(), 'closed' => false]);
        $this->assertSame(['ready', null], $this->today($m), 'a service call alone does not hold a machine by default');
        $this->saveRules(['call' => 1] + self::ALL_ON);
        $this->assertSame(['service', 'call'], $this->today($m));
        ServiceTask::create(['machine_id' => $m->id, 'item' => 'Fix leak', 'done' => false, 'added_at' => now()]);
        $this->assertSame(['service', 'task'], $this->today($m));
        $call->update(['closed' => true]);
        $this->saveRules(['task' => 0] + self::ALL_ON);
        $this->assertSame(['ready', null], $this->today($m));

        $client = DB::table('clients')->insertGetId(['name' => 'C '.uniqid()]);
        $job = RentalJob::forceCreate(['machine_id' => $m->id, 'client_id' => $client, 'status' => 'confirmed', 'rental_type' => 'monthly',
            'start_date' => today()->subDays(30), 'end_date' => today()->subDays(3), 'rate' => 1000]);
        Movement::create(['machine_id' => $m->id, 'job_id' => $job->id, 'kind' => 'mob', 'status' => 'done', 'planned_date' => today()->subDays(30), 'done_at' => now()->subDays(30)]);
        Movement::create(['machine_id' => $m->id, 'job_id' => $job->id, 'kind' => 'demob', 'status' => 'planned', 'planned_date' => today()->subDays(3)]);
        $this->assertSame(['rented', 'demob'], $this->today($m));

        // Home counts the same as Fleet, before and after the change.
        $home = fn () => $this->get('/')->assertOk()->viewData('fleet');
        $before = $home();
        $this->saveRules(['demob' => 0, 'task' => 0] + self::ALL_ON);
        $this->assertSame(['ready', null], $this->today($m));
        $this->get('/fleet/'.$m->id)->assertSee('DEMOB not done');
        $after = $home();
        $this->assertSame([$before->own_fleet, $before->on_rent - 1, $before->rental_ready + 1], [$after->own_fleet, $after->on_rent, $after->rental_ready]);
    }
}
