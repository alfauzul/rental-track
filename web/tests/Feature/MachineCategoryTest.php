<?php

namespace Tests\Feature;

use App\Models\Machine;
use App\Models\Staff;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/** zul 23 Dec (update-67): machine category in Fleet, and new jobs searched by category, model or machine ID. */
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

    public function test_category_is_picked_from_the_list_or_created(): void
    {
        $admin = $this->person('admin');
        $this->machine(['machine_type' => 'scissor_lift', 'category' => 'ScissorElectric19']);
        $base = ['unit_id' => 'MC-'.uniqid(), 'machine_type' => 'boom_lift', 'ownership' => 'own_fleet', 'in_fleet' => '1', 'active' => '1'];

        $this->actingAs($admin)->get('/fleet/new')->assertOk()->assertSee('ScissorElectric19')->assertSee('+ Create new category');
        $this->actingAs($admin)->post('/fleet', $base + ['category' => '__new', 'category_new' => ''])->assertSessionHasErrors('category_new');

        // Created with a new machine, then offered to every other one.
        $this->actingAs($admin)->post('/fleet', $base + ['category' => '__new', 'category_new' => ' SpiderDiesel49 '])->assertSessionHasNoErrors();
        $m = Machine::where('unit_id', $base['unit_id'])->firstOrFail();
        $this->assertSame('SpiderDiesel49', $m->category);
        $this->actingAs($admin)->get('/fleet/new')->assertSee('value="SpiderDiesel49"', false);
        $this->actingAs($admin)->get("/fleet/{$m->id}/edit")->assertSee('<option value="SpiderDiesel49" selected', false);

        // Picked from the list; a leftover new name is ignored. An existing name typed differently is the same category.
        $this->actingAs($admin)->put("/fleet/{$m->id}", $base + ['category' => 'ScissorElectric19', 'category_new' => 'Left over'])->assertSessionHasNoErrors();
        $this->assertSame('ScissorElectric19', $m->refresh()->category);
        $this->actingAs($admin)->put("/fleet/{$m->id}", $base + ['category' => '__new', 'category_new' => 'scissor electric 19'])->assertSessionHasNoErrors();
        $this->assertSame('ScissorElectric19', $m->refresh()->category);
        $this->actingAs($admin)->put("/fleet/{$m->id}", $base + ['category' => ''])->assertSessionHasNoErrors();
        $this->assertNull($m->refresh()->category);
    }

    public function test_fleet_list_filters_searches_and_sorts_by_category(): void
    {
        $admin = $this->person('admin');
        $big = $this->machine(['machine_type' => 'boom_lift', 'category' => 'TelescopicDiesel120']);
        $small = $this->machine(['machine_type' => 'boom_lift', 'category' => 'TelescopicDiesel60']);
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
        $a = $this->machine(['machine_type' => 'scissor_lift', 'category' => 'ScissorElectric19']);
        $b = $this->machine(['machine_type' => 'scissor_lift', 'category' => 'ScissorElectric32']);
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

    public function test_category_lists_run_awp_scissor_telescopic_articulating_then_height(): void
    {
        $admin = $this->person('admin');
        $order = ['AWPElectric30', 'AWPElectric40', 'ScissorElectric19', 'ScissorElectric40', 'ScissorDiesel53', 'TelescopicDiesel60', 'TelescopicDiesel120',
            'ArticulatingElectric30', 'ArticulatingDiesel45', 'ArticulatingElectric45', 'ArticulatingDiesel60', 'SpiderDiesel49'];
        $units = collect($order)->shuffle()->mapWithKeys(fn ($c) => [$c => $this->machine(['machine_type' => 'other', 'category' => $c])->unit_id]);
        $options = array_map(fn ($c) => 'value="'.$c.'"', $order);

        foreach (['/fleet', '/fleet/new', '/rental/new'] as $page) {
            $this->actingAs($admin)->get($page)->assertOk()->assertSeeInOrder($options, false);
        }
        $this->actingAs($admin)->get('/fleet?sort=category')->assertSeeInOrder(array_map(fn ($c) => '<strong>'.$units[$c].'</strong>', $order), false);
        $this->actingAs($admin)->get('/fleet?sort=category&dir=desc')->assertOk();
    }
}
