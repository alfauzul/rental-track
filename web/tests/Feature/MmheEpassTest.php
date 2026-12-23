<?php

namespace Tests\Feature;

use App\Models\Machine;
use App\Models\Staff;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/** zul 23 Dec (update-73): "Track MMHE e-Pass" on a machine, and the page with its Active and Expired lists. */
class MmheEpassTest extends TestCase
{
    use DatabaseTransactions;

    private function person(string $role): Staff
    {
        return Staff::forceCreate(['name' => 'Ep '.$role, 'email' => 'ep'.uniqid().'@equip-inc.com', 'role' => $role, 'active' => true, 'must_change_password' => false]);
    }

    public function test_ticking_needs_a_date_and_unticking_keeps_it(): void
    {
        $admin = $this->person('admin');
        $base = ['unit_id' => 'EP-'.uniqid(), 'machine_type' => 'boom_lift', 'ownership' => 'own_fleet', 'in_fleet' => '1', 'active' => '1'];
        $date = today()->addDays(12)->toDateString();

        $this->actingAs($admin)->get('/fleet/new')->assertOk()->assertSee('Track MMHE e-Pass')->assertDontSee('name="mmhe_epass"', false);
        $this->post('/fleet', $base + ['mmhe_epass_tracked' => '1', 'mmhe_epass_expiry' => ''])->assertSessionHasErrors('mmhe_epass_expiry');
        $this->post('/fleet', $base + ['mmhe_epass_tracked' => '0', 'mmhe_epass_expiry' => ''])->assertSessionHasNoErrors();
        $m = Machine::where('unit_id', $base['unit_id'])->firstOrFail();
        $this->assertFalse($m->mmhe_epass_tracked);
        $this->get('/fleet/mmhe-epass')->assertDontSee('<strong>'.$m->unit_id.'</strong>', false);

        $this->put("/fleet/{$m->id}", $base + ['mmhe_epass_tracked' => '1', 'mmhe_epass_expiry' => $date])->assertSessionHasNoErrors();
        $this->assertSame($date, $m->refresh()->mmhe_epass_expiry->toDateString());
        $this->get('/fleet/mmhe-epass')->assertSee($m->unit_id)->assertSee('12 days to expiry');
        $this->get("/fleet/{$m->id}")->assertOk()->assertSee('12 days to expiry');

        $this->put("/fleet/{$m->id}", $base + ['mmhe_epass_tracked' => '0', 'mmhe_epass_expiry' => ''])->assertSessionHasNoErrors();
        $this->assertSame($date, $m->refresh()->mmhe_epass_expiry->toDateString());
        $this->get('/fleet/mmhe-epass')->assertDontSee('<strong>'.$m->unit_id.'</strong>', false);
    }

    public function test_page_splits_active_and_expired_with_day_counts(): void
    {
        $make = fn (int $days, array $x = []) => Machine::forceCreate($x + ['unit_id' => 'EP'.$days.'-'.uniqid(), 'machine_type' => 'boom_lift', 'ownership' => 'own_fleet',
            'mmhe_epass_tracked' => true, 'mmhe_epass_expiry' => today()->addDays($days)])->unit_id;
        $far = $make(5000);
        $today = $make(0);
        $one = $make(1);
        $old = $make(-5000, ['hidden' => true]);
        $yesterday = $make(-1, ['ownership' => 'cross_rent']);

        $this->actingAs($this->person('sales'))->get('/fleet/mmhe-epass')->assertOk()->assertSeeInOrder([
            'aria-label="Active"', $today, 'Expires today', $one, '1 day to expiry', $far, '5000 days to expiry',
            'aria-label="Expired"', $yesterday, 'Expired for 1 day', $old, 'Inactive', 'Expired for 5000 days'], false);
        $this->get('/services')->assertSee('/fleet/mmhe-epass', false);
        $this->actingAs($this->person('view_only'))->get('/fleet/mmhe-epass')->assertForbidden();
    }
}
