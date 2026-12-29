<?php

namespace Tests\Feature;

use App\Http\Controllers\ServiceController;
use App\Models\InspectionReport;
use App\Models\Machine;
use App\Models\Movement;
use App\Models\Staff;
use App\Support\Readiness;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** DEMOB -> RI -> PDI -> Rental ready, with In service in between and a 7-day PDI (update-60). */
class ReadinessTest extends TestCase
{
    use DatabaseTransactions;

    private function machine(string $owner = 'own_fleet'): Machine
    {
        return Machine::forceCreate(['unit_id' => 'RD-'.uniqid(), 'model' => 'Z-45/25J', 'machine_type' => 'boom_lift', 'ownership' => $owner, 'in_fleet' => true]);
    }

    private function report(Machine $m, string $kind, $at, string $status = 'completed'): InspectionReport
    {
        return InspectionReport::forceCreate(['report_no' => 'T-'.uniqid(), 'machine_id' => $m->id, 'machine_type' => 'boom_lift', 'kind' => $kind,
            'status' => $status, 'report_date' => $at, 'inspection_type' => $kind === 'pm' ? 'First Quarterly / Every 250 Hours' : null]);
    }

    private function move(Machine $m, string $kind, $at): void
    {
        Movement::create(['machine_id' => $m->id, 'kind' => $kind, 'status' => 'done', 'planned_date' => $at, 'done_at' => $at]);
    }

    public function test_demob_ri_pdi_flow(): void
    {
        $m = $this->machine();
        $this->report($m, 'pm', now()->subDays(20)); // PM up to date
        $this->report($m, 'pdi', now()->subDays(30));
        $this->move($m, 'mob', now()->subDays(25));
        // Out on site: nothing to wait for.
        $this->assertNull(Readiness::of($m->id));

        $this->move($m, 'demob', now()->subDays(2));
        $this->assertSame('ri', Readiness::of($m->id)->stage);
        $this->report($m, 'receiving', now()->subDays(1), 'draft');
        $this->assertSame('ri', Readiness::of($m->id)->stage, 'a draft RI does not count');

        $this->report($m, 'receiving', now()->subDay());
        $this->assertSame('pdi', Readiness::of($m->id)->stage, 'the old PDI from before the demob does not count');

        $this->report($m, 'pdi', now());
        $this->assertNull(Readiness::of($m->id));
        $this->travel(8)->days();
        $this->assertSame('pdi_old', Readiness::of($m->id)->stage);
        $this->travelBack();

        // Cross rent machines are not inspected by us.
        $x = $this->machine('cross_rent');
        $this->move($x, 'demob', now()->subDay());
        $this->assertNull(Readiness::of($x->id));
    }

    public function test_pm_overdue_after_pdi_and_never_demobbed(): void
    {
        $m = $this->machine();
        $this->report($m, 'pm', now()->subMonths(4));
        $this->report($m, 'pdi', now()->subDay());
        $this->assertSame('pm', Readiness::of($m->id)->stage);

        $n = $this->machine(); // new machine, never demobbed: needs only a recent PDI
        $this->assertSame('pdi', Readiness::of($n->id)->stage);
        $this->report($n, 'pdi', now());
        $this->assertNull(Readiness::of($n->id));
    }

    public function test_fleet_and_service_pages_show_waiting_machines(): void
    {
        $admin = Staff::forceCreate(['name' => 'A '.uniqid(), 'email' => 'a'.uniqid().'@equip-inc.com', 'role' => 'admin', 'active' => true, 'must_change_password' => false]);
        $m = $this->machine();
        $this->move($m, 'demob', now()->subDay());

        $this->actingAs($admin)->get('/fleet?tab=service&q='.$m->unit_id)->assertOk()->assertSee($m->unit_id);
        $this->actingAs($admin)->get('/fleet/'.$m->id)->assertOk()->assertSee('Waiting for receiving inspection');
        $this->actingAs($admin)->get('/service/reports?kind=receiving')->assertOk()->assertSee('Waiting for receiving inspection')
            ->assertSee($m->unit_id)->assertSee('kind=receiving&amp;machine='.$m->id, false);
        $this->actingAs($admin)->get('/service')->assertOk()->assertSee('Waiting for inspection');

        // "All reports" lists every kind, without a waiting list; the other tabs keep to their own kind (update-80).
        $pm = $this->report($m, 'pm', now()->addDay());
        $ri = $this->report($m, 'receiving', now()->addDay(), 'draft');
        $this->actingAs($admin)->get('/service/reports?kind=all')->assertOk()->assertSee($pm->report_no)->assertSee($ri->report_no)
            ->assertSee('+ New report')->assertDontSee('id="wait-panel"', false);
        $this->actingAs($admin)->get('/service/reports?kind=all&status=draft')->assertSee($ri->report_no)->assertDontSee($pm->report_no);
        $this->actingAs($admin)->get('/service/reports')->assertSee($pm->report_no)->assertDontSee($ri->report_no);
        $this->actingAs($admin)->get('/')->assertOk();
        $this->actingAs($admin)->get('/service/due')->assertOk()->assertSee('class="wide">Where', false);
    }

    /** PM / RI / PDI Overdue on Home count the same machines as the pages they open, for Service access only (update-111). */
    public function test_home_overdue_cards(): void
    {
        $staff = fn (string $role) => Staff::forceCreate(['name' => 'H '.uniqid(), 'email' => 'h'.uniqid().'@equip-inc.com', 'role' => $role, 'active' => true, 'must_change_password' => false]);
        $before = ServiceController::overdueCounts();

        $pm = $this->machine();
        $this->report($pm, 'pm', now()->subMonths(4));
        $this->report($pm, 'pdi', now());
        $ri = $this->machine();
        $this->move($ri, 'demob', now()->subDay());
        $pdi = $this->machine();
        $this->move($pdi, 'demob', now()->subDays(2));
        $this->report($pdi, 'receiving', now()->subDay());
        $this->move($this->machine('cross_rent'), 'demob', now()->subDay()); // not ours: never counted

        $now = ServiceController::overdueCounts();
        $this->assertSame(['pm' => $before['pm'] + 1, 'ri' => $before['ri'] + 1, 'pdi' => $before['pdi'] + 1], $now);

        $page = $this->actingAs($staff('admin'))->get('/')->assertOk();
        foreach (['PM' => $now['pm'], 'RI' => $now['ri'], 'PDI' => $now['pdi']] as $name => $n) {
            $page->assertSee('<strong>'.$n.'</strong><span>'.$name.' Overdue</span>', false);
        }
        $page->assertSee('/service/due?tab=overdue', false);

        $none = $staff('sales');
        DB::table('staff_access')->insert(['staff_id' => $none->id, 'module' => 'service', 'level' => 'none']);
        $this->actingAs($none)->get('/')->assertOk()->assertSee('Mobs today')->assertDontSee('PM Overdue');
    }

    /** One-time clear of old DEMOBs without an RI (update-151): on to the PDI, and a later DEMOB needs its RI again. */
    public function test_cleared_demob_needs_no_ri(): void
    {
        $m = $this->machine();
        $this->report($m, 'pm', now()->subDays(20));
        $this->move($m, 'demob', now()->subDays(40));
        $this->assertSame('ri', Readiness::of($m->id)->stage);

        Movement::where('machine_id', $m->id)->update(['ri_cleared_for' => DB::raw('done_at')]);
        $this->assertSame('pdi', Readiness::of($m->id)->stage);
        $this->report($m, 'pdi', now());
        $this->assertNull(Readiness::of($m->id));

        // Undone and marked done again: another done_at, so the RI is needed.
        Movement::where('machine_id', $m->id)->update(['done_at' => now()->subDays(39)]);
        $this->assertSame('ri', Readiness::of($m->id)->stage);
        Movement::where('machine_id', $m->id)->update(['ri_cleared_for' => DB::raw('done_at')]);
        $this->assertNull(Readiness::of($m->id));

        $this->move($m, 'demob', now()->subDay());
        $this->assertSame('ri', Readiness::of($m->id)->stage, 'a later DEMOB needs its RI');
    }
}
