<?php

namespace Tests\Feature;

use App\Models\Machine;
use App\Models\Staff;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/** zul 23 Dec (update-66): machine category in Fleet, and new jobs searched by category, model or machine ID. */
class MachineCategoryTest extends TestCase
{
    use DatabaseTransactions;

    private function person(string $role): Staff
    {
        return Staff::forceCreate(['name' => 'Mc '.$role, 'email' => 'mc'.uniqid().'@equip-inc.com', 'role' => $role, 'active' => true, 'must_change_password' => false]);
    }

    private function machine(array $values): Machine
    {
        return Machine::forceCreate($values + ['unit_id' => 'MC-'.uniqid(), 'model' => 'MC-MODEL', 'ownership' => 'own_fleet', 'in_fleet' => true]);
    }

    public function test_category_name_is_made_from_its_parts(): void
    {
        $this->assertSame('ScissorElectric19', Machine::categoryName('scissor_lift', null, 'electric', 19));
        $this->assertSame('ArticulatingDiesel60', Machine::categoryName('boom_lift', 'articulating', 'diesel', '60'));
        $this->assertSame('AWPElectric30', Machine::categoryName('awp', null, 'electric', 30));
        $this->assertNull(Machine::categoryName('boom_lift', null, 'diesel', 60));
        $this->assertNull(Machine::categoryName('other', null, 'diesel', 60));
    }

    public function test_category_is_set_when_adding_and_editing_a_machine(): void
    {
        $admin = $this->person('admin');
        $base = ['unit_id' => 'MC-'.uniqid(), 'machine_type' => 'boom_lift', 'ownership' => 'own_fleet', 'in_fleet' => '1', 'active' => '1'];

        $this->actingAs($admin)->get('/fleet/new')->assertOk()->assertSee('Machine category');
        // Half filled in is refused; nothing filled in is fine.
        $this->actingAs($admin)->post('/fleet', $base + ['power' => 'diesel'])->assertSessionHasErrors(['boom_style', 'platform_height'])->assertSessionDoesntHaveErrors('power');
        $this->actingAs($admin)->post('/fleet', $base)->assertSessionHasNoErrors();
        $m = Machine::where('unit_id', $base['unit_id'])->firstOrFail();
        $this->assertNull($m->category);

        $this->actingAs($admin)->put("/fleet/{$m->id}", $base + ['boom_style' => 'articulating', 'power' => 'diesel', 'platform_height' => '60'])->assertSessionHasNoErrors();
        $this->assertSame('ArticulatingDiesel60', $m->refresh()->category);
        $this->actingAs($admin)->get("/fleet/{$m->id}")->assertSee('ArticulatingDiesel60');

        // A height that is not in the list; then a scissor lift drops the boom style.
        $this->actingAs($admin)->put("/fleet/{$m->id}", $base + ['boom_style' => 'telescopic', 'power' => 'diesel', 'platform_height' => 'other', 'platform_height_other' => '150'])->assertSessionHasNoErrors();
        $this->assertSame('TelescopicDiesel150', $m->refresh()->category);
        $this->actingAs($admin)->put("/fleet/{$m->id}", ['machine_type' => 'scissor_lift', 'boom_style' => 'telescopic', 'power' => 'electric', 'platform_height' => '32'] + $base)->assertSessionHasNoErrors();
        $this->assertSame('ScissorElectric32', $m->refresh()->category);
        $this->assertNull($m->boom_style);
    }

    public function test_fleet_list_filters_searches_and_sorts_by_category(): void
    {
        $admin = $this->person('admin');
        $big = $this->machine(['machine_type' => 'boom_lift', 'boom_style' => 'telescopic', 'power' => 'diesel', 'platform_height' => 120]);
        $small = $this->machine(['machine_type' => 'boom_lift', 'boom_style' => 'telescopic', 'power' => 'diesel', 'platform_height' => 60]);
        $none = $this->machine(['machine_type' => 'boom_lift']);
        $row = fn ($m) => '<strong>'.$m->unit_id.'</strong>';

        $this->actingAs($admin)->get('/fleet?category=TelescopicDiesel60')->assertSee($row($small), false)->assertDontSee($row($big), false)->assertDontSee($row($none), false);
        $this->actingAs($admin)->get('/fleet?category=none')->assertSee($row($none), false)->assertDontSee($row($small), false);
        $this->actingAs($admin)->get('/fleet?q=telescopicdiesel')->assertSee($row($big), false)->assertDontSee($row($none), false);
        $this->actingAs($admin)->get('/fleet?sort=category')->assertSeeInOrder([$row($small), $row($big), $row($none)], false);
    }

    public function test_new_job_finds_machines_by_category(): void
    {
        $sales = $this->person('sales');
        $a = $this->machine(['machine_type' => 'scissor_lift', 'power' => 'electric', 'platform_height' => 19]);
        $b = $this->machine(['machine_type' => 'scissor_lift', 'power' => 'electric', 'platform_height' => 32]);
        $dates = 'start='.today()->toDateString().'&end='.today()->addDays(10)->toDateString();

        $this->actingAs($sales)->get('/rental/new')->assertOk()->assertSee('All categories')->assertSee('ScissorElectric19');
        foreach (['', '&view=calendar'] as $view) {
            $this->actingAs($sales)->get("/rental/new?$dates&category=ScissorElectric19$view")->assertOk()
                ->assertSee('<strong>'.$a->unit_id.'</strong>', false)->assertDontSee('<strong>'.$b->unit_id.'</strong>', false);
        }
        // Category and machine ID together; the job form lists the category for its search box.
        $this->actingAs($sales)->get("/rental/new?$dates&category=ScissorElectric19&unit={$b->unit_id}")->assertSee('No machines in ScissorElectric19');
        $this->actingAs($sales)->get('/rental/new?skip=1')->assertOk()->assertSee('ScissorElectric32');
    }
}
