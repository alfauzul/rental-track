<?php

namespace Tests\Feature;

use App\Models\BackCharge;
use App\Models\Client;
use App\Models\JobRemark;
use App\Models\Machine;
use App\Models\RentalJob;
use App\Models\ServiceCall;
use App\Models\Staff;
use App\Support\Money;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** zul 27 Dec (update-105): commercial figures show only to people with Accounts access, view or edit. */
class MoneyAccessTest extends TestCase
{
    use DatabaseTransactions;

    /** @param array<string, string> $levels module levels that differ from the role's */
    private function person(string $role, array $levels = []): Staff
    {
        $s = Staff::forceCreate(['name' => 'Mo '.$role.uniqid(), 'email' => 'mo'.uniqid().'@equip-inc.com', 'role' => $role, 'active' => true, 'must_change_password' => false]);
        foreach ($levels as $m => $l) {
            DB::table('staff_access')->insert(['staff_id' => $s->id, 'module' => $m, 'level' => $l]);
        }

        return $s;
    }

    private function job(array $x = []): RentalJob
    {
        $m = Machine::forceCreate(['unit_id' => 'MO'.uniqid(), 'model' => 'MO-1', 'machine_type' => 'boom_lift', 'ownership' => 'own_fleet']);
        $c = Client::forceCreate(['name' => 'Money client '.uniqid()]);

        return RentalJob::forceCreate($x + ['machine_id' => $m->id, 'client_id' => $c->id, 'status' => 'confirmed', 'rental_type' => 'monthly', 'rate' => 4321,
            'transport' => 'delivery', 'transport_charge' => 987, 'remarks' => 'Crane loader RM 1,700 for 5 units',
            'start_date' => today()->subDays(5), 'end_date' => today()->addDays(20)]);
    }

    private const FIGURES = ['4,321.00', '987.00', '1,700', '654.00', '333.00', '7,777', '5,555'];

    private function assertNoFigures($res): void
    {
        $res->assertOk();
        foreach (self::FIGURES as $f) {
            $res->assertDontSee($f, false);
        }
    }

    public function test_job_client_backcharge_and_service_call_pages(): void
    {
        $j = $this->job();
        JobRemark::create(['job_id' => $j->id, 'author' => 'Someone', 'body' => 'Demob charged at RM7,777 to invoice', 'created_at' => now()]);
        $b = BackCharge::create(['job_id' => $j->id, 'client_name' => 'x', 'machine_unit_id' => $j->machine->unit_id, 'amount' => 654, 'sales_remarks' => 'Fuel pump 5,555', 'issued' => false, 'created_at' => now()]);
        $call = ServiceCall::create(['job_id' => $j->id, 'machine_id' => $j->machine_id, 'reported_at' => now(), 'reported_by' => 'x', 'issue' => 'Painting RM 5,555',
            'closed' => true, 'closed_at' => now(), 'service_remarks' => 'Labour RM 5,555', 'chargeable' => true, 'amount_to_charge' => 333, 'remarks_to_accounts' => 'Handrail 5,555']);
        $unit = $j->machine->unit_id;
        $pages = ["/rental?q=$unit", "/rental?q=$unit&sort=rate", "/rental/{$j->id}", "/clients/{$j->client_id}", "/service/calls/{$call->id}", "/service/calls?tab=all&q=$unit", "/service"];

        foreach (['logistics', 'service', 'view_only'] as $role) {
            $this->actingAs($this->person($role));
            foreach ($pages as $p) {
                $this->assertNoFigures($this->get($p));
            }
            $this->get("/rental/{$j->id}")->assertDontSee('<dt>Rate</dt>', false)->assertSee('Crane loader RM ••• for 5 units')->assertSee('Demob charged at RM ••• to invoice')->assertSee('Delivery by us');
            $this->get('/analysis')->assertForbidden();
            $this->get('/rates')->assertForbidden();
        }
        // Service sees backcharges by default, now without the amounts.
        $this->actingAs($this->person('service'));
        foreach (["/back-charges?q=$unit", "/back-charges?q=$unit&sort=amount&dir=desc", "/back-charges/{$b->id}"] as $p) {
            $this->assertNoFigures($this->get($p)->assertSee($unit));
        }
        $this->get('/back-charges?q=5,555')->assertDontSee($unit);

        // Accounts access, view is enough, whatever the role.
        foreach ([$this->person('sales'), $this->person('accounts'), $this->person('admin'), $this->person('logistics', ['accounts' => 'view'])] as $who) {
            $this->actingAs($who);
            $this->get("/rental/{$j->id}")->assertSee('RM 4,321.00 / month')->assertSee('RM 987.00')->assertSee('RM 1,700')->assertSee('RM7,777');
            $this->get("/rental?q=$unit")->assertSee('RM 4,321.00 / month');
            $this->get("/service/calls/{$call->id}")->assertSee('RM 333.00')->assertSee('Handrail 5,555');
        }
        $this->actingAs($this->person('sales'))->get("/back-charges/{$b->id}")->assertSee('654.00')->assertSee('Fuel pump 5,555');
        $this->get('/analysis')->assertOk();
        // Taking Accounts away from a sales person hides them, and the Reports pages with them.
        $this->actingAs($this->person('sales', ['accounts' => 'none']));
        $this->assertNoFigures($this->get("/rental/{$j->id}")->assertSee('+ Backcharge'));
        $this->get('/analysis')->assertForbidden();
        $this->get('/favourites')->assertOk()->assertDontSee('Rental Rate')->assertDontSee('/analysis"', false);
    }

    public function test_rental_edit_without_accounts_keeps_the_rate(): void
    {
        $j = $this->job(['start_date' => today()->addDays(5), 'sales_pic' => 'Nobody']);
        $me = $this->person('logistics', ['rental' => 'edit']);
        $this->actingAs($me);
        $this->get("/rental/{$j->id}/edit")->assertOk()->assertDontSee('4321')->assertDontSee('987')->assertDontSee('1,700')->assertDontSee('name="rate"', false)
            ->assertDontSee('check-rates')->assertSee('RM ••• for 5 units');
        $form = ['status' => 'confirmed', 'transport' => 'self_collect', 'rental_type' => 'daily', 'rate' => 1, 'transport_charge' => 2, 'remarks' => 'New: Crane loader RM ••• for 6 units'];
        $this->put("/rental/{$j->id}", $form)->assertSessionHasNoErrors()->assertRedirect();
        $j->refresh();
        $this->assertSame(['4321.00', '987.00', 'monthly', 'self_collect'], [$j->rate, $j->transport_charge, $j->rental_type, $j->transport]);
        $this->assertSame('New: Crane loader RM 1,700 for 6 units', $j->remarks);
        $this->put("/rental/{$j->id}", ['remarks' => 'RM ••• and RM •••'] + $form)->assertSessionHasErrors('remarks');

        // A copy takes the rate along unseen; a new job has the rate typed in.
        $m = Machine::forceCreate(['unit_id' => 'MO'.uniqid(), 'machine_type' => 'boom_lift', 'ownership' => 'own_fleet']);
        $this->get("/rental/new?skip=1&copy={$j->id}")->assertOk()->assertDontSee('4321')->assertDontSee('987')->assertSee('Same rate and charges as '.$j->number());
        $this->post('/rental', ['duplicate_of' => $j->id, 'client_name' => $j->client->name, 'machine_id' => $m->id, 'status' => 'tentative', 'transport' => 'delivery',
            'start_date' => today()->toDateString(), 'end_date' => today()->addDays(3)->toDateString(), 'remarks' => 'Crane RM •••'])->assertSessionHasNoErrors();
        $n = RentalJob::where('machine_id', $m->id)->firstOrFail();
        $this->assertSame(['4321.00', '987.00', 'monthly', 'Crane RM 1,700'], [$n->rate, $n->transport_charge, $n->rental_type, $n->remarks]);
        $this->get('/rental/new?skip=1')->assertOk()->assertSee('name="rate"', false)->assertDontSee('check-rates');
        // With Accounts access the form is as before.
        $this->actingAs($this->person('sales'))->get("/rental/{$j->id}/edit")->assertSee('value="4321.00"', false)->assertSee('check-rates');
        $this->put("/rental/{$j->id}", ['rate' => 50, 'rental_type' => 'daily'] + $form)->assertSessionHasNoErrors();
        $this->assertSame('50.00', $j->refresh()->rate);
    }

    public function test_backcharge_edit_without_accounts_keeps_the_amount(): void
    {
        $j = $this->job();
        $this->actingAs($this->person('service', ['back_charge' => 'edit']));
        $this->post('/back-charges', ['job' => $j->number(), 'amount' => 654, 'sales_remarks' => 'Pump RM 654', 'issued' => '0'])->assertSessionHasNoErrors();
        $b = BackCharge::where('job_id', $j->id)->firstOrFail();
        $this->get("/back-charges/{$b->id}/edit")->assertOk()->assertDontSee('654')->assertDontSee('name="amount"', false);
        $this->put("/back-charges/{$b->id}", ['issued' => '1', 'invoice_no' => 'TIV1', 'invoice_date' => today()->toDateString(), 'amount' => 1])->assertSessionHasNoErrors();
        $b->refresh();
        $this->assertSame([654.0, 'Pump RM 654', true], [(float) $b->amount, $b->sales_remarks, (bool) $b->issued]);
    }

    public function test_service_call_texts_and_notifications(): void
    {
        $j = $this->job();
        $svc = $this->person('service');
        $other = $this->person('service');
        $call = ServiceCall::create(['job_id' => $j->id, 'machine_id' => $j->machine_id, 'reported_at' => now(), 'reported_by' => 'x', 'issue' => 'Paint RM 5,555 agreed', 'closed' => false]);
        $this->actingAs($svc)->get("/service/calls/{$call->id}/edit")->assertDontSee('5,555');
        $this->put("/service/calls/{$call->id}", ['machine_id' => $j->machine_id, 'reported_at' => now()->format('Y-m-d\TH:i'), 'issue' => 'Paint RM ••• agreed, red'])->assertSessionHasNoErrors();
        $this->assertSame('Paint RM 5,555 agreed, red', $call->refresh()->issue);
        // Service enters the amount when closing; afterwards only Accounts sees it.
        $this->post("/service/calls/{$call->id}/close", ['closed_at' => now()->format('Y-m-d\TH:i'), 'service_remarks' => 'Painted, RM 5,555', 'visited' => '0', 'chargeable' => '1', 'amount_to_charge' => 333])->assertSessionHasNoErrors();
        $this->assertSame([333.0, 'Painted, RM 5,555'], [$call->refresh()->amount_to_charge, $call->service_remarks]);
        $this->assertNoFigures($this->get("/service/calls/{$call->id}")->assertSee('Painted, RM •••'));
        $this->assertSame('Painted, RM •••', DB::table('user_notifications')->where('staff_id', $other->id)->where('type', 'service_call_closed')->value('body'));

        // An old accounts notification is not in the list at all (zul 28 Dec); amounts in other kinds are masked.
        DB::table('user_notifications')->insert(['staff_id' => $svc->id, 'type' => 'accounts', 'title' => 'Payment RM 5,555.00 for X', 'body' => 'Client · RM 5,555.00', 'created_at' => now()]);
        DB::table('user_notifications')->insert(['staff_id' => $svc->id, 'type' => 'service_call_closed', 'title' => 'Old call', 'body' => 'Agreed RM 5,555.00', 'created_at' => now()]);
        $this->assertNoFigures($this->get('/notifications')->assertDontSee('Payment')->assertSee('Agreed RM •••'));
    }

    public function test_mask(): void
    {
        foreach (['RM600 = ok' => 'RM ••• = ok', 'rm 2,206.50, RM200-300' => 'RM •••, RM •••', '2500/month' => 'RM •••', '29/10/20 - 03/11/20 (6 days)' => '29/10/20 - 03/11/20 (6 days)',
            'FARM 5, 40FT, GS-3246' => 'FARM 5, 40FT, GS-3246', 'Extend for 4 days' => 'Extend for 4 days'] as $in => $out) {
            $this->assertSame($out, Money::mask($in));
        }
    }
}
