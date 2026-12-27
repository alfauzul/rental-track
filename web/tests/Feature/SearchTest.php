<?php

namespace Tests\Feature;

use App\Models\BackCharge;
use App\Models\BillingLine;
use App\Models\Client;
use App\Models\Machine;
use App\Models\RentalJob;
use App\Models\Staff;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The search bar on Home (update-106). */
class SearchTest extends TestCase
{
    use DatabaseTransactions;

    private function person(string $role, array $levels = []): Staff
    {
        $s = Staff::forceCreate(['name' => 'Se '.$role, 'email' => 'se'.uniqid().'@equip-inc.com', 'role' => $role, 'active' => true, 'must_change_password' => false]);
        foreach ($levels as $m => $l) {
            DB::table('staff_access')->insert(['staff_id' => $s->id, 'module' => $m, 'level' => $l]);
        }

        return $s;
    }

    private RentalJob $job;

    private BackCharge $charge;

    private function data(): void
    {
        $m = Machine::forceCreate(['unit_id' => 'QZ7-45D', 'model' => 'QZM-1', 'machine_type' => 'boom_lift', 'ownership' => 'own_fleet']);
        Machine::forceCreate(['unit_id' => 'QZ77-45D', 'model' => 'QZM-1', 'machine_type' => 'boom_lift', 'ownership' => 'cross_rent', 'hidden' => true]);
        $c = Client::forceCreate(['name' => 'Quizzle Marine 100% Sdn Bhd', 'phone' => '012-7654321']);
        Client::forceCreate(['name' => 'Quizzle Deleted', 'deleted_at' => now()]);
        $this->job = RentalJob::forceCreate(['machine_id' => $m->id, 'client_id' => $c->id, 'status' => 'confirmed', 'rental_type' => 'monthly', 'rate' => 4321,
            'transport' => 'delivery', 'site_name' => 'Quayville Yard', 'start_date' => today()->subDays(5), 'end_date' => today()->addDays(20)]);
        BillingLine::forceCreate(['job_id' => $this->job->id, 'client_name' => $c->name, 'machine_unit_id' => 'QZ7-45D', 'due_date' => today()->subDays(5), 'period_start' => today()->subDays(5), 'period_end' => today()->addDays(20), 'amount_to_invoice' => 6543,
            'invoiced' => true, 'invoice_no' => 'QIV0199/001', 'invoice_date' => today(), 'invoiced_amount' => 6543]);
        $this->charge = BackCharge::create(['job_id' => $this->job->id, 'client_name' => $c->name, 'machine_unit_id' => 'QZ7-45D', 'amount' => 777, 'sales_remarks' => 'Qfuel pump 5,555',
            'issued' => true, 'invoice_no' => 'QIV0199/002', 'created_at' => now()]);
    }

    public function test_home_bar_opens_search_and_finds_each_kind(): void
    {
        $this->data();
        $this->actingAs($this->person('sales'));
        $this->get('/')->assertOk()->assertSee('action="'.route('search').'"', false)->assertSee('Search unit, client or invoice no.');
        $this->get('/search')->assertOk()->assertSee('Searches machines, clients, rental jobs, invoices and backcharges.');
        $this->get('/search?q=q')->assertOk()->assertSee('at least 2');
        $this->get('/search?q[]=x&only[]=y')->assertOk();

        $fleet = 'href="'.route('fleet.show', $this->job->machine_id).'"';
        $client = 'href="'.route('clients.show', $this->job->client_id).'"';
        $job = 'href="'.route('rental.show', $this->job).'"';
        $charge = 'href="'.route('back-charges.show', $this->charge).'"';
        // The unit however it is typed; the exact unit comes before a longer one.
        foreach (['QZ7-45D', 'qz745d', 'QZ7 45D'] as $q) {
            $this->get('/search?q='.urlencode($q))->assertOk()->assertSee($fleet, false)->assertSee($job, false)->assertSee('On rental')->assertSee('QIV0199/001');
        }
        $this->get('/search?q=QZ7')->assertSeeInOrder(['QZ7-45D', 'QZ77-45D', 'Inactive']);
        $this->get('/search?q=quizzle+marine')->assertSee($client, false)->assertSee($job, false)->assertDontSee('Quizzle Deleted');
        // Every word must match, over client, unit and site; % and _ are plain characters.
        $this->get('/search?q=quizzle+quayville')->assertSee($job, false)->assertDontSee($client, false);
        $this->get('/search?q='.urlencode('100%'))->assertSee($client, false);
        $this->get('/search?q='.urlencode('%%'))->assertSee('Nothing found');
        foreach (['RJ-'.str_pad((string) $this->job->id, 5, '0', STR_PAD_LEFT), 'rj'.$this->job->id] as $q) {
            $this->get('/search?q='.$q)->assertSee($job, false);
        }
        $this->get('/search?q=QIV0199/001')->assertSee('6,543.00')->assertDontSee($charge, false)->assertDontSee($job, false);
        $this->get('/search?q=QIV0199/002')->assertSee($charge, false)->assertSee('777.00');
    }

    public function test_only_what_the_person_may_open_and_no_figures_without_accounts(): void
    {
        $this->data();
        foreach (['service', 'logistics', 'view_only'] as $role) {
            $this->actingAs($this->person($role));
            $this->get('/')->assertSee('Search unit, client or job no.');
            foreach (['QZ7', 'quizzle', 'QIV0199', 'QIV0199/001', 'QIV0199&only=invoices', '5,555', '6543'] as $q) {
                $res = $this->get('/search?q='.$q)->assertOk()->assertDontSee('QIV0199/001</strong>', false);
                foreach (['6,543', '4,321', '777.00', 'Qfuel'] as $f) {
                    $res->assertDontSee($f, false);
                }
            }
            $this->get('/search?q=QZ7')->assertSee('Quizzle Marine');
        }
        // Service sees backcharges by default, without the amounts.
        $this->actingAs($this->person('service'))->get('/search?q=QIV0199')->assertSee('QIV0199/002');
        $this->actingAs($this->person('logistics'))->get('/search?q=QIV0199')->assertSee('Nothing found');
        $this->get('/search?q=QZ7')->assertDontSee('QIV0199');
        $this->actingAs($this->person('view_only'))->get('/search?q=QZ7')->assertDontSee('/fleet/'.$this->job->machine_id, false);
        $none = $this->person('view_only', array_fill_keys(['rental', 'move', 'service'], 'none'));
        $this->actingAs($none)->get('/search?q=QZ7')->assertOk()->assertSee('Nothing found')->assertDontSee('Quizzle');
        auth()->logout();
        $this->get('/search?q=QZ7')->assertRedirect('/login');
    }

    public function test_see_all_pages_through_one_kind(): void
    {
        $this->data();
        for ($i = 1; $i <= 60; $i++) {
            Client::forceCreate(['name' => sprintf('Zebrano %02d', $i)]);
        }
        $this->actingAs($this->person('sales'));
        $this->get('/search?q=zebrano')->assertSee('See all 60')->assertSee('Zebrano 05')->assertDontSee('Zebrano 06');
        $this->get('/search?q=zebrano&page=2')->assertSee('Zebrano 05');
        $this->get('/search?q=zebrano&only=clients')->assertSee('Zebrano 50')->assertDontSee('Zebrano 51')->assertSee('Page 1 of 2');
        $this->get('/search?q=zebrano&only=clients&page=2')->assertSee('Zebrano 60');
    }
}
