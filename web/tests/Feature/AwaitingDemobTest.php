<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Machine;
use App\Models\Movement;
use App\Models\RentalJob;
use App\Models\Staff;
use App\Support\Availability;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Rental past its end date with the DEMOB not done: still On rental, and highlighted (update-94). */
class AwaitingDemobTest extends TestCase
{
    use DatabaseTransactions;

    private function admin(): Staff
    {
        return Staff::forceCreate(['name' => 'T Admin', 'email' => 'a'.uniqid().'@equip-inc.com', 'role' => 'admin', 'active' => true, 'must_change_password' => false]);
    }

    private function machine(array $extra = []): Machine
    {
        $m = Machine::forceCreate($extra + ['unit_id' => 'AD-'.uniqid(), 'model' => 'GS-1930', 'machine_type' => 'scissor_lift', 'ownership' => 'own_fleet', 'in_fleet' => true, 'current_hourmeter' => 100]);
        // A fresh PDI, so without a rental it would be Rental ready.
        DB::table('inspection_reports')->insert(['report_no' => 'PDI-'.uniqid(), 'machine_id' => $m->id, 'machine_type' => 'scissor_lift', 'kind' => 'pdi', 'status' => 'completed', 'report_date' => now()]);

        return $m;
    }

    private function job(Machine $m, int $start, int $end, string $status = 'confirmed', bool $mobbed = true): RentalJob
    {
        $c = Client::forceCreate(['name' => 'AD CLIENT '.uniqid()]);
        $j = RentalJob::forceCreate(['client_id' => $c->id, 'machine_id' => $m->id, 'status' => $status, 'rental_type' => 'monthly', 'rate' => 3000, 'sales_pic' => 'Aida',
            'start_date' => today()->addDays($start), 'end_date' => today()->addDays($end), 'mob_date' => today()->addDays($start), 'demob_date' => today()->addDays($end)]);
        Movement::create(['job_id' => $j->id, 'machine_id' => $m->id, 'kind' => 'mob', 'planned_date' => $j->start_date] + ($mobbed ? ['status' => 'done', 'done_at' => $j->start_date] : ['status' => 'planned']));
        Movement::create(['job_id' => $j->id, 'machine_id' => $m->id, 'kind' => 'demob', 'planned_date' => $j->end_date, 'status' => $status === 'cancelled' ? 'cancelled' : 'planned']);

        return $j;
    }

    private function state(Machine $m, int $from = 0, int $to = 0): object
    {
        $t = CarbonImmutable::today();

        return Availability::check($t->addDays($from), $t->addDays($to), null, $m->unit_id)->first();
    }

    private function homeCounts(): array
    {
        $f = $this->get('/')->assertOk()->viewData('fleet');

        return [(int) $f->on_rent, (int) $f->rental_ready, (int) $f->in_service];
    }

    public function test_machine_stays_on_rental_until_the_demob_is_done(): void
    {
        $this->actingAs($this->admin());
        $m = $this->machine();
        [$rent, $ready, $service] = $this->homeCounts();
        $this->assertSame('ready', $this->state($m)->state);

        $j = $this->job($m, -20, -2);
        $this->assertSame([$rent + 1, $ready - 1, $service], $this->homeCounts());
        $now = $this->state($m);
        $this->assertSame('rented', $now->state);
        $this->assertStringContainsString('DEMOB not done', $now->note);
        $this->assertNull($now->freeFrom);
        // A later period: may be back by then, bookable with the warning.
        $later = $this->state($m, 5, 9);
        $this->assertSame('ready', $later->state);
        $this->assertStringContainsString('DEMOB not done', $later->note);

        // An open workshop task does not move it out of On rental either.
        DB::table('service_tasks')->insert(['machine_id' => $m->id, 'item' => 'Check', 'done' => 0, 'added_at' => now()]);
        $this->assertSame([$rent + 1, $ready - 1, $service], $this->homeCounts());

        Movement::where('job_id', $j->id)->where('kind', 'demob')->update(['status' => 'done', 'done_at' => now()]);
        $this->assertSame([$rent, $ready - 1, $service + 1], $this->homeCounts());
        $this->assertSame('service', $this->state($m)->state);
    }

    public function test_only_confirmed_live_jobs_whose_machine_has_not_moved_on(): void
    {
        $late = $this->job($this->machine(), -20, -1);
        $noMob = $this->job($this->machine(), -20, -1, 'confirmed', false);
        $today = $this->job($this->machine(), -20, 0);
        $cancelled = $this->job($this->machine(), -20, -1, 'cancelled');
        $deleted = $this->job($this->machine(), -20, -1);
        $deleted->update(['deleted_at' => now()]);
        $m = $this->machine();
        $old = $this->job($m, -40, -20);
        $this->job($m, -10, 5); // mobbed for another job since
        $x = $this->machine();
        $waiting = $this->job($x, -20, -1);
        $this->job($x, 0, 5, 'confirmed', false); // next job planned, not mobbed yet

        $ids = RentalJob::awaitingDemobIds();
        foreach ([$late, $noMob, $waiting] as $j) {
            $this->assertTrue($ids->contains($j->id));
        }
        foreach ([$today, $cancelled, $deleted, $old] as $j) {
            $this->assertFalse($ids->contains($j->id));
        }
        $this->assertSame('rented', $this->state($x)->state);
    }

    public function test_rental_list_and_pages_highlight_the_job(): void
    {
        $this->actingAs($this->admin());
        $m = $this->machine();
        $j = $this->job($m, -20, -2);
        $running = $this->job($this->machine(), -1, 20);

        $list = $this->get('/rental')->assertOk()->assertSee('past the end date with the DEMOB not done');
        $list->assertSee('class="flagged"', false);
        $ids = collect($list->viewData('jobs')->items())->pluck('id');
        $this->assertTrue($ids->search($j->id) !== false && ($ids->search($running->id) === false || $ids->search($j->id) < $ids->search($running->id)));
        $this->assertFalse(collect($this->get('/rental?tab=ended&q='.$m->unit_id)->viewData('jobs')->items())->contains('id', $j->id));

        $demob = $j->movements()->where('kind', 'demob')->first();
        $this->get('/rental/'.$j->id)->assertOk()->assertSee('update the end date')->assertSee(route('moves.edit', $demob), false);
        $this->get('/fleet?tab=rented&q='.$m->unit_id)->assertOk()->assertSee('DEMOB not done');
        $this->get('/fleet/'.$m->id)->assertOk()->assertSee('DEMOB not done');
        $this->get('/schedule?q='.$m->unit_id)->assertOk()->assertSee('g-bar late', false);
        $this->get('/clients/'.$j->client_id)->assertOk()->assertSee('flagged', false);
        $this->get('/clients?tab=on_rent&q='.urlencode($j->client->name))->assertOk()->assertSee($j->client->name);

        // Updating the end date clears it.
        $this->post('/rental/'.$j->id.'/dates', ['field' => 'end', 'date' => today()->addDays(10)->toDateString()]);
        $this->assertFalse(RentalJob::awaitingDemobIds()->contains($j->id));
        $this->assertSame('rented', $this->state($m)->state);
    }
}
