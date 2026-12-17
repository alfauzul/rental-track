<?php

namespace Tests\Feature;

use App\Models\Machine;
use App\Models\Staff;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class FleetTest extends TestCase
{
    use DatabaseTransactions;

    private function person(string $role): Staff
    {
        return Staff::forceCreate(['name' => 'T '.$role, 'email' => $role.uniqid().'@equip-inc.com', 'role' => $role, 'active' => true, 'must_change_password' => false]);
    }

    public function test_fleet_list_details_add_and_edit(): void
    {
        $admin = $this->person('admin');
        $unit = 'FT-'.uniqid();

        $this->actingAs($admin)->post('/fleet', ['unit_id' => $unit, 'model' => 'GS-1930', 'machine_type' => 'scissor_lift', 'ownership' => 'own_fleet', 'in_fleet' => '1', 'active' => '1',
            'pma_no' => 'PMA-1', 'pma_expiry' => today()->addDays(10)->toDateString(), 'operator_manual_url' => 'https://example.com/m.pdf'])->assertRedirect();
        $m = Machine::where('unit_id', $unit)->firstOrFail();
        $this->assertTrue($m->in_fleet);

        $this->actingAs($admin)->get('/fleet?q='.$unit)->assertOk()->assertSee($unit)->assertSee('Rental ready')->assertSee('PMA near expiry');
        $this->actingAs($admin)->get('/fleet?tab=rented&q='.$unit)->assertOk()->assertDontSee('<strong>'.$unit.'</strong>', false);
        $this->actingAs($admin)->get('/fleet?sort=pma&dir=desc')->assertOk();
        // Own fleet by default; the toggle shows cross rent only.
        $this->actingAs($admin)->get('/fleet?owner=cross_rent&q='.$unit)->assertDontSee('<strong>'.$unit.'</strong>', false)->assertSee('cross rent machines');
        $this->actingAs($admin)->get("/fleet/{$m->id}")->assertOk()->assertSee('PMA-1')->assertSee('Operator manual')->assertSee('No rental jobs yet.');

        // Duplicate ID refused; bad link refused.
        $this->actingAs($admin)->post('/fleet', ['unit_id' => $unit, 'machine_type' => 'other', 'ownership' => 'own_fleet', 'active' => '1'])->assertSessionHasErrors('unit_id');
        $this->actingAs($admin)->put("/fleet/{$m->id}", ['unit_id' => $unit, 'machine_type' => 'scissor_lift', 'ownership' => 'cross_rent', 'active' => '1', 'operator_manual_url' => 'not a link'])->assertSessionHasErrors('operator_manual_url');
        $this->actingAs($admin)->put("/fleet/{$m->id}", ['unit_id' => $unit, 'machine_type' => 'scissor_lift', 'ownership' => 'cross_rent', 'active' => '0'])->assertRedirect("/fleet/{$m->id}");
        $m->refresh();
        $this->assertSame('cross_rent', $m->ownership);
        $this->assertFalse($m->in_fleet);
        $this->assertTrue($m->hidden);
        $this->actingAs($admin)->get('/fleet?q='.$unit)->assertDontSee('<strong>'.$unit.'</strong>', false);
        $this->actingAs($admin)->get('/fleet?owner=cross_rent&tab=inactive&q='.$unit)->assertSee('<strong>'.$unit.'</strong>', false)->assertSee('Inactive');
        $this->actingAs($admin)->get("/fleet/{$m->id}")->assertSee('Inactive (left out of availability checks)');

        // Sales: view only on master data.
        $sales = $this->person('sales');
        $this->actingAs($sales)->get('/fleet')->assertOk()->assertDontSee('+ Add machine');
        $this->actingAs($sales)->get("/fleet/{$m->id}/edit")->assertForbidden();
    }
}
