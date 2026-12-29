<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\InvoiceLine;
use App\Models\Machine;
use App\Models\Movement;
use App\Models\RentalJob;
use App\Models\Staff;
use App\Support\Availability;
use App\Support\Depots;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** DEMOB done on or before the end date: the machine is no longer On rental (update-147). */
class BackBeforeEndTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(Staff::forceCreate(['name' => 'T Admin', 'email' => 'a'.uniqid().'@equip-inc.com', 'role' => 'admin', 'active' => true, 'must_change_password' => false]));
    }

    private function machine(): Machine
    {
        return Machine::forceCreate(['unit_id' => 'BE-'.uniqid(), 'model' => 'GS-1930', 'machine_type' => 'scissor_lift', 'ownership' => 'own_fleet', 'in_fleet' => true, 'current_hourmeter' => 100]);
    }

    private function job(Machine $m, int $start, int $end): RentalJob
    {
        $c = Client::forceCreate(['name' => 'BE CLIENT '.uniqid()]);
        $j = RentalJob::forceCreate(['client_id' => $c->id, 'machine_id' => $m->id, 'status' => 'confirmed', 'rental_type' => 'monthly', 'rate' => 3000, 'sales_pic' => 'Aida', 'site_name' => 'Subang Jaya',
            'start_date' => today()->addDays($start), 'end_date' => today()->addDays($end), 'mob_date' => today()->addDays($start), 'demob_date' => today()->addDays($end)]);
        Movement::create(['job_id' => $j->id, 'machine_id' => $m->id, 'kind' => 'mob', 'planned_date' => $j->start_date, 'status' => 'done', 'done_at' => $j->start_date]);
        Movement::create(['job_id' => $j->id, 'machine_id' => $m->id, 'kind' => 'demob', 'planned_date' => $j->end_date, 'status' => 'planned']);

        return $j;
    }

    private function demob(RentalJob $j): Movement
    {
        $move = $j->movements()->where('kind', 'demob')->first();
        $this->put('/moves/'.$move->id, ['done_at' => now()->format('Y-m-d\TH:i'), 'hourmeter' => 120, 'depot' => Depots::names()->keys()->first()])->assertSessionHasNoErrors()->assertRedirect();

        return $move->fresh();
    }

    private function state(Machine $m, int $from = 0, int $to = 0): object
    {
        $t = CarbonImmutable::today();

        return Availability::check($t->addDays($from), $t->addDays($to), null, $m->unit_id)->first();
    }

    private function report(Machine $m, string $kind): void
    {
        DB::table('inspection_reports')->insert(['report_no' => 'T-'.uniqid(), 'machine_id' => $m->id, 'machine_type' => 'scissor_lift', 'kind' => $kind, 'status' => 'completed', 'report_date' => now()]);
    }

    private function listed(string $tab, RentalJob $j): bool
    {
        return collect($this->get('/rental?tab='.$tab.'&q='.$j->number())->assertOk()->viewData('jobs')->items())->contains('id', $j->id);
    }

    private function book(Machine $m, int $start, int $end)
    {
        return $this->post('/rental', ['client_name' => 'BE NEXT '.uniqid(), 'machine_id' => $m->id, 'status' => 'confirmed', 'rental_type' => 'monthly', 'rate' => 100,
            'start_date' => today()->addDays($start)->toDateString(), 'end_date' => today()->addDays($end)->toDateString()]);
    }

    public function test_demob_on_the_last_day_moves_the_machine_to_in_service(): void
    {
        $m = $this->machine();
        $j = $this->job($m, -1, 0);
        $before = $this->get('/')->viewData('fleet');
        $this->assertSame('rented', $this->state($m)->state);
        $this->assertTrue($this->listed('on_rent', $j));

        $this->demob($j);
        $now = $this->state($m);
        $this->assertSame('service', $now->state);
        $this->assertSame('Waiting for receiving inspection', $now->note);
        $this->assertNull(Depots::site($now));
        $after = $this->get('/')->viewData('fleet');
        $this->assertSame([$before->on_rent - 1, $before->in_service + 1], [$after->on_rent, $after->in_service]);
        $this->assertFalse($this->listed('on_rent', $j));
        $this->assertTrue($this->listed('ended', $j));
        $this->get('/rental/'.$j->id)->assertOk()->assertSee($j->number().' · Ended')->assertDontSee('Invoices still follow');
        $this->get('/fleet/'.$m->id)->assertOk()->assertSee('In service')->assertDontSee('(rental site)')->assertSee(Depots::names()->first());
    }

    public function test_early_demob_frees_the_machine_but_not_the_billing(): void
    {
        $m = $this->machine();
        $j = $this->job($m, -40, 20);
        \App\Billing\Billing::sync($j->fresh(['machine', 'client']));
        $lines = fn () => InvoiceLine::where('job_id', $j->id)->orderBy('id')->get(['due_date', 'period_end', 'amount_to_invoice'])->toArray();
        $billed = $lines();
        $move = $this->demob($j);
        \App\Billing\Billing::sync($j->fresh(['machine', 'client']));
        $this->assertSame($billed, $lines());

        $this->get('/rental/'.$j->id)->assertOk()->assertSee('Invoices still follow the rental period')->assertSee('change the end date');
        $this->get('/rental?tab=ended&q='.$j->number())->assertSee('Back before end date');
        $this->get('/clients/'.$j->client_id)->assertOk()->assertSee('Back before end date');
        $this->get('/schedule?q='.$m->unit_id)->assertOk()->assertSee(', back '.today()->format('j M Y'), false);

        $this->report($m, 'receiving');
        $this->assertSame('Waiting for pre-delivery inspection', $this->state($m)->note);
        $this->report($m, 'pdi');
        $this->assertSame('ready', $this->state($m, 0, 10)->state);

        // It can go out again before the old end date; the old job can still be edited and shortened.
        $this->book($m, 2, 10)->assertSessionHasNoErrors();
        $next = RentalJob::where('machine_id', $m->id)->where('id', '!=', $j->id)->firstOrFail();
        $this->assertSame('rented', $this->state($m, 3, 4)->state);
        $this->put('/rental/'.$j->id, ['status' => 'confirmed', 'rental_type' => 'monthly', 'rate' => 3000, 'site_name' => 'New site'])->assertSessionHasNoErrors();
        $this->assertSame('New site', $j->fresh()->site_name);
        $this->post('/rental/'.$j->id.'/dates', ['field' => 'end', 'date' => today()->toDateString(), 'confirm_early' => 1])->assertSessionMissing('error');
        $this->assertTrue($j->fresh()->end_date->isToday());

        // Undo: out again, with a word about the other booking.
        $j->fresh()->update(['end_date' => today()->addDays(20)]);
        $this->post('/moves/'.$move->id.'/undo')->assertSessionHas('status', fn ($s) => str_contains($s, $next->number()));
        $this->assertSame('rented', $this->state($m)->state);
        $this->assertTrue($this->listed('on_rent', $j));
    }

    public function test_the_days_it_was_out_stay_taken(): void
    {
        $m = $this->machine();
        $j = $this->job($m, -10, 10);
        $this->book($m, 1, 5)->assertSessionHasErrors('machine_id'); // still out
        $this->demob($j);
        $this->book($m, -3, 5)->assertSessionHasErrors('machine_id');
        $this->assertEmpty(array_filter($m->fresh()->deleteBlockers(), fn ($w) => str_contains($w, 'rental')));
        $this->book($m, 0, 5)->assertSessionHasNoErrors();
    }

    public function test_a_demob_marked_on_a_job_not_started_keeps_its_booking(): void
    {
        $m = $this->machine();
        $j = $this->job($m, 3, 9);
        Movement::where('job_id', $j->id)->where('kind', 'demob')->update(['status' => 'done', 'done_at' => now()]);
        $this->assertSame('rented', $this->state($m, 4, 5)->state);
        $this->assertSame('upcoming', $j->fresh()->phase());
    }
}
