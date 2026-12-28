<?php

namespace Tests\Feature;

use App\Models\Machine;
use App\Models\Staff;
use App\Support\Analysis;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** zul 19 Dec (update-51): Analysis for sales, accounts and admin; utilization and income for a date range. */
class AnalysisTest extends TestCase
{
    use DatabaseTransactions;

    private function person(string $role): Staff
    {
        return Staff::forceCreate(['name' => 'An '.$role.' '.uniqid(), 'email' => 'an'.uniqid().'@equip-inc.com', 'role' => $role, 'active' => true, 'must_change_password' => false]);
    }

    public function test_only_sales_accounts_and_admin_see_analysis(): void
    {
        foreach (['sales' => 200, 'accounts' => 200, 'admin' => 200, 'logistics' => 403, 'service' => 403, 'view_only' => 403] as $role => $code) {
            $res = $this->actingAs($this->person($role))->get('/analysis?range=last_month');
            $res->assertStatus($code);
        }
        $this->actingAs($this->person('sales'))->get('/rates')->assertOk();
        $this->actingAs($this->person('sales'))->get('/rates/edit')->assertForbidden();
        $this->actingAs($this->person('admin'))->get('/rates/edit')->assertOk();
    }

    public function test_utilization_potential_and_firmed_income(): void
    {
        // Only the test machines count: park everything else.
        DB::table('machines')->update(['in_fleet' => false]);
        DB::table('rate_card')->insert(['model' => 'TEST-AN', 'ownership' => 'own_fleet', 'monthly_rate' => 3000, 'weekly_rate' => 1000, 'daily_rate' => 300]);
        $a = Machine::forceCreate(['unit_id' => 'AN-'.uniqid(), 'model' => 'TEST-AN', 'machine_type' => 'scissor_lift', 'ownership' => 'own_fleet', 'in_fleet' => true]);
        $b = Machine::forceCreate(['unit_id' => 'AN-'.uniqid(), 'model' => 'TEST-AN', 'machine_type' => 'scissor_lift', 'ownership' => 'own_fleet', 'in_fleet' => true]);
        $client = DB::table('clients')->insertGetId(['name' => 'Analysis client']);
        // Machine A rented the whole of June 2031 (monthly 3,000); B idle.
        DB::table('rental_jobs')->insert(['machine_id' => $a->id, 'client_id' => $client, 'status' => 'confirmed', 'start_date' => '2031-06-01', 'end_date' => '2031-06-30',
            'rental_type' => 'monthly', 'rate' => 3000, 'transport_charge' => 200]);

        $r = Analysis::build(CarbonImmutable::parse('2031-06-01'), CarbonImmutable::parse('2031-06-30'));
        $this->assertSame(2, $r['units']);
        $this->assertEqualsWithDelta(0.5, $r['utilization'], 0.0001);
        $this->assertEqualsWithDelta(6000, $r['potential'], 0.01);
        // Rent only; transport is a figure of its own (zul 28 Dec, update-109).
        $this->assertEqualsWithDelta(3000, $r['firmed_total'], 0.01);
        $this->assertEqualsWithDelta(3000, $r['trend']['2031-06']['firmed'], 0.01);
        $this->assertEqualsWithDelta(3000, $r['clients']['Analysis client'], 0.01);
        $this->assertEqualsWithDelta(200, $r['transport_total'], 0.01);
        $this->assertEqualsWithDelta(0.5, $r['dollar'], 0.0001);
        $this->assertEqualsWithDelta(1.0, $r['realisation'], 0.0001);

        // Half of June: half the potential and half the rent.
        $h = Analysis::build(CarbonImmutable::parse('2031-06-16'), CarbonImmutable::parse('2031-06-30'));
        $this->assertEqualsWithDelta(3000, $h['potential'], 0.01);
        $this->assertEqualsWithDelta(1500, $h['counted_firmed'], 0.01);
        $this->assertEqualsWithDelta(0, $h['transport_total'], 0.01); // the job started before the range
    }

    public function test_utilization_table_by_model_or_category(): void
    {
        DB::table('machines')->update(['in_fleet' => false]);
        DB::table('rate_card')->insert(['model' => 'TEST-CA', 'ownership' => 'own_fleet', 'monthly_rate' => 3000]);
        foreach (['TEST-CA' => 'ScissorElectric32', 'TEST-CB' => 'ScissorElectric32', 'TEST-CC' => null] as $model => $category) {
            Machine::forceCreate(['unit_id' => 'AC-'.uniqid(), 'model' => $model, 'category' => $category, 'machine_type' => 'scissor_lift', 'ownership' => 'own_fleet', 'in_fleet' => true]);
        }
        $a = Analysis::build(CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-01-31'));
        $cats = collect($a['categories'])->keyBy('name');
        $this->assertCount(3, $a['models']);
        $this->assertSame(2, $cats['ScissorElectric32']['units']);
        $this->assertSame(1, $cats['ScissorElectric32']['no_rate']); // TEST-CB has no End User rate
        $this->assertSame(62, $cats['ScissorElectric32']['available']);
        $this->assertEquals(3000, $cats['ScissorElectric32']['potential']);
        $this->assertSame(1, $cats['No category']['units']);

        $this->actingAs($this->person('admin'))->get('/analysis')->assertOk()->assertSee('data-by="category"', false)
            ->assertSee('Transport income')->assertDontSee('Idle machines')
            ->assertSee('data-col="dollar"', false)->assertSee('Scissor<wbr>Electric32', false)->assertSee('1 of 2 without End User rate');
    }
}
