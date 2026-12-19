<?php

namespace Tests\Feature;

use App\Models\Machine;
use App\Models\Staff;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** zul 19 Dec: PM, PMA and service monitoring only for own fleet; cross rent machines left out. */
class CrossRentMonitoringTest extends TestCase
{
    use DatabaseTransactions;

    public function test_cross_rent_machines_are_not_monitored(): void
    {
        DB::table('staff')->update(['notify_enabled' => false]);
        $svc = Staff::forceCreate(['name' => 'CR svc '.uniqid(), 'email' => 'cr'.uniqid().'@equip-inc.com', 'role' => 'service', 'active' => true, 'must_change_password' => false]);
        $mk = fn ($own) => Machine::forceCreate(['unit_id' => strtoupper(substr($own, 0, 2)).'-'.uniqid(), 'model' => 'GS-1930', 'machine_type' => 'scissor_lift',
            'ownership' => $own, 'in_fleet' => true, 'pma_expiry' => today()->addDays(2)->toDateString()]);
        $own = $mk('own_fleet');
        $cross = $mk('cross_rent');
        foreach ([$own, $cross] as $m) {
            DB::table('inspection_reports')->insert(['report_no' => 'PM-T-'.uniqid(), 'machine_id' => $m->id, 'machine_type' => 'scissor_lift', 'status' => 'completed',
                'kind' => 'pm', 'inspection_type' => 'First Quarterly', 'report_date' => today()->subMonths(4)->toDateString(), 'hourmeter' => 90]);
        }

        $this->assertSame('near', $own->pmaState());
        $this->assertNull($cross->pmaState());
        $this->assertTrue((bool) $own->serviceDue?->overdue);
        $this->assertNull($cross->serviceDue);

        $this->actingAs($svc)->get('/service/reports/new?kind=pm')->assertOk()->assertSee($own->unit_id)->assertDontSee($cross->unit_id);
        $this->actingAs($svc)->get('/service/pma?tab=near')->assertOk()->assertSee($own->unit_id)->assertDontSee($cross->unit_id);
        $this->actingAs($svc)->get('/service/pma?tab=near&owner=cross_rent')->assertOk()->assertDontSee($cross->unit_id);
        $this->actingAs($svc)->get('/service/due?tab=all')->assertOk()->assertDontSee($cross->unit_id);
        $this->actingAs($svc)->post('/service/reports', ['kind' => 'pm', 'machine_id' => $cross->id])->assertSessionHasErrors('machine_id');

        $svc->forceFill(['notify_enabled' => true])->save();
        DB::table('app_settings')->where('name', 'notify_pma_last_run')->delete();
        $this->artisan('billing:daily --no-email')->assertSuccessful();
        $titles = DB::table('user_notifications')->where('staff_id', $svc->id)->pluck('title')->implode('|');
        $this->assertStringContainsString($own->unit_id, $titles);
        $this->assertStringNotContainsString($cross->unit_id, $titles);
    }
}
