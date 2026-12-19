<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Driver;
use App\Models\Machine;
use App\Models\Movement;
use App\Models\RentalJob;
use App\Models\Staff;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class ClientsDriversVehiclesTest extends TestCase
{
    use DatabaseTransactions;

    private function person(string $role): Staff
    {
        return Staff::forceCreate(['name' => 'T '.$role, 'email' => $role.uniqid().'@equip-inc.com', 'role' => $role, 'active' => true, 'must_change_password' => false]);
    }

    public function test_clients_list_add_edit_delete(): void
    {
        $sales = $this->person('sales');
        $name = 'CDV CLIENT '.uniqid();

        $this->actingAs($sales)->get('/clients')->assertOk()->assertSee('+ Add client');
        $this->actingAs($sales)->post('/clients', ['name' => $name, 'customer_type' => 'End User', 'pic_name' => 'Ali', 'phone' => '012-345 6789',
            'email' => 'ali@example.com', 'address_line1' => '1 Jalan A', 'postcode' => '43200', 'city' => 'Cheras', 'state' => 'Selangor', 'payment_term_days' => 30])
            ->assertRedirect();
        $c = Client::where('name', $name)->firstOrFail();
        $this->assertSame('1 Jalan A, 43200 Cheras, Selangor', $c->full_address);
        $this->actingAs($sales)->get('/clients?q='.urlencode($name))->assertOk()->assertSee($name);
        $this->actingAs($sales)->get('/clients?tab=no_jobs&q='.urlencode($name))->assertSee($name);
        $this->actingAs($sales)->get('/clients?sort=last&dir=desc')->assertOk();
        $this->actingAs($sales)->get("/clients/{$c->id}")->assertOk()->assertSee('wa.me/60123456789', false)->assertSee('30 days');
        $this->actingAs($sales)->get("/clients/{$c->id}/edit")->assertOk();
        // Same name twice is refused; bad email refused.
        $this->actingAs($sales)->post('/clients', ['name' => $name])->assertSessionHasErrors('name');
        $this->actingAs($sales)->put("/clients/{$c->id}", ['name' => $name, 'email' => 'nope'])->assertSessionHasErrors('email');
        $this->actingAs($sales)->get('/rental/new?client='.urlencode($name).'&skip=1')->assertOk()->assertSee('value="'.$name.'"', false);

        // A client with jobs cannot be deleted; one without can.
        $m = Machine::create(['unit_id' => 'CDV-'.uniqid(), 'machine_type' => 'boom_lift']);
        RentalJob::create(['client_id' => $c->id, 'machine_id' => $m->id, 'status' => 'confirmed', 'rental_type' => 'monthly', 'rate' => 1000, 'start_date' => today()->subDay(), 'end_date' => today()->addMonth()]);
        $this->actingAs($sales)->get('/clients?tab=on_rent&q='.urlencode($name))->assertSee($name);
        $this->actingAs($sales)->delete("/clients/{$c->id}")->assertSessionHas('error');
        $this->assertNull($c->fresh()->deleted_at);
        $other = Client::create(['name' => $name.' B']);
        $this->actingAs($sales)->delete("/clients/{$other->id}")->assertRedirect('/clients');
        $this->assertNotNull($other->fresh()->deleted_at);

        // Logistics: view only (master view), no add; service role likewise.
        $log = $this->person('logistics');
        $this->actingAs($log)->get('/clients')->assertOk()->assertDontSee('+ Add client');
        $this->actingAs($log)->get('/clients/new')->assertForbidden();
        $this->actingAs($this->person('view_only'))->get('/clients')->assertOk();
    }

    public function test_drivers_and_vehicles(): void
    {
        $log = $this->person('logistics');
        $plate = 'CDV '.random_int(1000, 9999);
        $this->actingAs($log)->post('/vehicles', ['plate_no' => strtolower($plate), 'vehicle_type' => 'Self Loader', 'tonne' => '10'])->assertRedirect();
        $v = Vehicle::where('plate_no', $plate)->firstOrFail();
        $this->actingAs($log)->post('/vehicles', ['plate_no' => $plate])->assertSessionHasErrors('plate_no');

        // A trip typed in before the driver was in the list gets linked when the driver is added.
        $m = Machine::create(['unit_id' => 'CDV-'.uniqid(), 'machine_type' => 'scissor_lift']);
        $mv = Movement::create(['machine_id' => $m->id, 'kind' => 'mob', 'status' => 'done', 'planned_date' => today(), 'driver_name' => 'Ahmad Test', 'vehicle_id' => $v->id]);
        $this->actingAs($log)->get('/drivers')->assertOk()->assertSee('Ahmad Test')->assertSee('Typed in on MOB/DEMOB');
        $this->actingAs($log)->post('/drivers', ['name' => 'Ahmad Test', 'phone' => '019-111 2222', 'plate_no' => $plate, 'company' => 'CDV TRANSPORT'])
            ->assertRedirect()->assertSessionHas('status', fn ($s) => str_contains($s, '1 earlier trip'));
        $d = Driver::where('name', 'AHMAD TEST')->firstOrFail();
        $this->assertSame($d->id, $mv->fresh()->driver_id);

        $this->actingAs($log)->get("/drivers/{$d->id}")->assertOk()->assertSee($plate)->assertSee($m->unit_id)->assertSee('wa.me/60191112222', false);
        $this->actingAs($log)->get('/drivers?company=CDV+TRANSPORT')->assertSee('AHMAD TEST');
        $this->actingAs($log)->get('/drivers?sort=trips&dir=desc')->assertOk();
        $this->actingAs($log)->get('/vehicles?q='.urlencode(str_replace(' ', '', $plate)))->assertOk()->assertSee($plate)->assertSee('AHMAD TEST');
        $this->actingAs($log)->get("/vehicles/{$v->id}")->assertOk()->assertSee('AHMAD TEST')->assertSee($m->unit_id);
        $this->actingAs($log)->get("/vehicles/{$v->id}/edit")->assertOk()->assertSee('Photo uploads need Google Drive');

        $this->actingAs($log)->delete("/drivers/{$d->id}")->assertRedirect('/drivers');
        $this->actingAs($log)->get('/drivers?q=AHMAD')->assertDontSee('drivers/'.$d->id.'"', false);
        $this->actingAs($log)->delete("/vehicles/{$v->id}")->assertRedirect('/vehicles');

        // Accounts: master view, no move edit -> can look, cannot add.
        $acc = $this->person('accounts');
        $this->actingAs($acc)->get('/vehicles')->assertOk()->assertDontSee('+ Add vehicle');
        $this->actingAs($acc)->get('/drivers/new')->assertForbidden();
        $this->actingAs($this->person('view_only'))->get('/drivers')->assertOk();
    }
}
