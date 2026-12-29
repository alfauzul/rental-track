<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Machine;
use App\Models\Movement;
use App\Models\RentalJob;
use App\Models\Staff;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Depots: Fleet filter and column, chosen when a DEMOB is done, list in Settings (update-115, 116). */
class DepotTest extends TestCase
{
    use DatabaseTransactions;

    private function person(string $role): Staff
    {
        return Staff::forceCreate(['name' => 'T '.$role, 'email' => $role.uniqid().'@equip-inc.com', 'role' => $role, 'active' => true, 'must_change_password' => false]);
    }

    private function machine(?string $depot, string $ownership = 'own_fleet'): Machine
    {
        return Machine::forceCreate(['unit_id' => 'DP-'.uniqid(), 'model' => 'GS-1930', 'machine_type' => 'scissor_lift', 'ownership' => $ownership,
            'in_fleet' => true, 'depot_id' => $depot ? $this->depot($depot) : null]);
    }

    private function depot(string $name): int
    {
        return DB::table('depots')->where('name', $name)->value('id');
    }

    /** On rental today, with a planned DEMOB. */
    private function demob(Machine $m, string $site = 'Site Pengerang'): Movement
    {
        $job = RentalJob::forceCreate(['client_id' => Client::forceCreate(['name' => 'C '.uniqid()])->id, 'machine_id' => $m->id, 'status' => 'confirmed',
            'start_date' => today()->subDays(5), 'end_date' => today()->addDays(5), 'rental_type' => 'monthly', 'rate' => 3000, 'site_name' => $site]);

        return Movement::create(['job_id' => $job->id, 'machine_id' => $m->id, 'kind' => 'demob', 'status' => 'planned', 'planned_date' => today()]);
    }

    private function done(array $more = []): array
    {
        return $more + ['done_at' => now()->format('Y-m-d\TH:i'), 'hourmeter' => '10'];
    }

    public function test_fleet_is_filtered_by_depot_and_shows_the_site_while_on_rental(): void
    {
        $yard = $this->machine('I-Parc');
        $out = $this->machine('I-Parc');
        $unset = $this->machine(null);
        $this->demob($out);
        $this->actingAs($this->person('sales'));
        $list = fn (string $q) => $this->get('/fleet?'.$q)->assertOk();

        $list('depot='.$this->depot('I-Parc'))->assertSee($yard->unit_id)->assertDontSee($out->unit_id)->assertDontSee($unset->unit_id);
        $list('depot='.$this->depot('MMHE'))->assertDontSee($yard->unit_id);
        $list('depot=rental')->assertSee($out->unit_id)->assertSee('Site Pengerang')->assertDontSee($yard->unit_id)->assertDontSee($unset->unit_id);
        $list('')->assertSee('>Rental site</option>', false);
        $list('depot=none')->assertSee($unset->unit_id)->assertDontSee($out->unit_id);
        $list('depot=999999')->assertSee($yard->unit_id)->assertSee($out->unit_id);
        $list('sort=depot&q=DP-')->assertSeeInOrder([$yard->unit_id, $out->unit_id, $unset->unit_id]);
        $this->get('/fleet/'.$out->id)->assertSee('Site Pengerang (rental site)');
        $this->get('/fleet/'.$yard->id)->assertSee('I-Parc');
        $this->get('/fleet/depots')->assertForbidden(); // sales cannot edit machines
    }

    public function test_demob_done_asks_for_the_depot_and_moves_the_machine_there(): void
    {
        $m = $this->machine('I-Parc');
        $demob = $this->demob($m);
        $this->actingAs($this->person('service'));

        $this->get("/moves/{$demob->id}/done")->assertOk()->assertSee('Choose the depot');
        $this->put("/moves/{$demob->id}", $this->done())->assertSessionHasErrors('depot');
        $this->put("/moves/{$demob->id}", $this->done(['depot' => 999999]))->assertSessionHasErrors('depot');
        $this->assertSame('planned', $demob->fresh()->status);

        $this->put("/moves/{$demob->id}", $this->done(['depot' => $this->depot('MMHE')]))->assertSessionHasNoErrors();
        $this->assertSame($this->depot('MMHE'), $m->fresh()->depot_id);
        $this->assertSame('MMHE', $demob->fresh()->to_location);
        $this->get('/demob?tab=done')->assertSee('To MMHE');
        $this->get("/rental/{$demob->job_id}")->assertSee('to MMHE');

        $this->post("/moves/{$demob->id}/undo")->assertSessionHas('status');
        $this->assertNull($demob->fresh()->to_location);
    }

    public function test_an_older_demob_entered_late_does_not_move_the_machine_back(): void
    {
        $m = $this->machine('I-Parc');
        $old = $this->demob($m);
        Movement::create(['machine_id' => $m->id, 'kind' => 'demob', 'status' => 'done', 'done_at' => now()->subDay(), 'to_location' => 'I-Parc']);
        $this->actingAs($this->person('logistics'))->put("/moves/{$old->id}", $this->done(['depot' => $this->depot('MMHE'), 'done_at' => now()->subDays(3)->format('Y-m-d\TH:i')]))->assertSessionHasNoErrors();
        $this->assertSame('MMHE', $old->fresh()->to_location);
        $this->assertSame($this->depot('I-Parc'), $m->fresh()->depot_id);
    }

    public function test_cross_rent_machines_have_no_depot(): void
    {
        $m = $this->machine(null, 'cross_rent');
        $demob = $this->demob($m);
        $mob = Movement::create(['job_id' => $demob->job_id, 'machine_id' => $m->id, 'kind' => 'mob', 'status' => 'planned', 'planned_date' => today(), 'to_location' => 'Site Pengerang']);
        $this->actingAs($this->person('admin'));
        foreach ([$mob, $demob] as $move) {
            $this->get("/moves/{$move->id}/done")->assertOk()->assertDontSee('Choose the depot');
            $this->put("/moves/{$move->id}", $this->done(['depot' => $this->depot('MMHE')]))->assertSessionHasNoErrors();
            $this->assertSame('done', $move->fresh()->status);
        }
        $this->assertNull($m->fresh()->depot_id);
        $this->assertNull($demob->fresh()->to_location);
        $this->post("/moves/{$mob->id}/undo");
        $this->assertSame('Site Pengerang', $mob->fresh()->to_location);

        // No column, filter or row; a depot in the address is ignored.
        $this->get('/fleet?owner=cross_rent&depot='.$this->depot('MMHE'))->assertOk()->assertSee($m->unit_id)->assertDontSee('All depots')->assertDontSee('Set depots');
        $this->get('/fleet/'.$m->id)->assertOk()->assertDontSee('<dt>Depot</dt>', false);
        $this->get('/fleet/depots')->assertDontSee($m->unit_id);
        $this->post('/fleet/depots', ['depot' => [$m->id => $this->depot('MMHE')], 'was' => [$m->id => '']])->assertSessionHas('status', 'Nothing was changed.');

        // One of ours changed to cross rent loses its depot.
        $own = $this->machine('MMHE');
        $this->put('/fleet/'.$own->id, ['unit_id' => $own->unit_id, 'machine_type' => 'scissor_lift', 'ownership' => 'cross_rent', 'depot_id' => $this->depot('MMHE'), 'active' => '1'])->assertRedirect();
        $this->assertNull($own->fresh()->depot_id);
    }

    public function test_admins_add_and_remove_depots(): void
    {
        $this->actingAs($this->person('logistics'))->get('/settings/depots')->assertForbidden();
        $this->post('/settings/depots', ['name' => 'X'])->assertForbidden();

        $this->actingAs($this->person('admin'))->get('/settings/depots')->assertOk()->assertSeeInOrder(['Bukit Kemuning', 'I-Parc', 'MMHE']);
        $this->post('/settings/depots', ['name' => ' '])->assertSessionHasErrors('name');
        $this->post('/settings/depots', ['name' => 'mmhe'])->assertSessionHasErrors('name');
        $this->post('/settings/depots', ['name' => ' Pasir  Gudang '])->assertSessionHas('status', 'Pasir Gudang added.');
        $id = $this->depot('Pasir Gudang');

        $yard = $this->machine('Pasir Gudang');
        $out = $this->machine('Pasir Gudang');
        $this->demob($out);
        $this->delete("/settings/depots/$id")->assertSessionHas('error', 'Pasir Gudang still has 1 machine. Move it to another depot first.');
        $yard->update(['depot_id' => $this->depot('MMHE')]);
        $this->delete("/settings/depots/$id")->assertSessionHas('status', 'Pasir Gudang removed.');
        $this->assertNull($out->fresh()->depot_id);
        $this->delete("/settings/depots/$id")->assertRedirect('/settings/depots');

        Machine::query()->update(['depot_id' => null]);
        DB::table('depots')->where('name', '!=', 'MMHE')->delete();
        $this->delete('/settings/depots/'.$this->depot('MMHE'))->assertSessionHas('error');
    }

    public function test_set_depots_saves_only_what_was_changed(): void
    {
        [$a, $b, $out] = [$this->machine(null), $this->machine('I-Parc'), $this->machine('I-Parc')];
        $this->demob($out);
        $this->actingAs($this->person('admin'));
        $this->get('/fleet/depots')->assertOk()->assertSee($a->unit_id)->assertSee($b->unit_id)->assertDontSee($out->unit_id);
        $this->get('/fleet/depots?depot=none')->assertSee($a->unit_id)->assertDontSee($b->unit_id);

        // While the page was open, a DEMOB put $b in MMHE: it was not touched on the page, so it stays there.
        $b->update(['depot_id' => $this->depot('MMHE')]);
        $this->post('/fleet/depots', ['depot' => [$a->id => $this->depot('Bukit Kemuning'), $b->id => $this->depot('I-Parc')], 'was' => [$a->id => '', $b->id => $this->depot('I-Parc')]])
            ->assertSessionHas('status', 'Depot saved for 1 machine.');
        $this->assertSame($this->depot('Bukit Kemuning'), $a->fresh()->depot_id);
        $this->assertSame($this->depot('MMHE'), $b->fresh()->depot_id);
        $this->post('/fleet/depots', ['depot' => [$a->id => 999999], 'was' => [$a->id => '']])->assertSessionHasErrors();
    }

    public function test_transporter_page_says_which_depot_and_agrees_with_mark_done(): void
    {
        $m = $this->machine('I-Parc');
        $demob = $this->demob($m);
        $job = $demob->job;
        $job->update(['site_map_url' => 'https://maps.app.goo.gl/abc?x=1&y=2']);
        $mob = Movement::create(['job_id' => $job->id, 'machine_id' => $m->id, 'kind' => 'mob', 'status' => 'planned', 'planned_date' => today()]);
        $this->actingAs($this->person('logistics'));
        $save = fn (Movement $move, array $more) => $this->put("/moves/{$move->id}/transporter", $more + ['transport' => 'delivery']);

        // MOB: starts with the machine's depot; the site and its link are on the page.
        $this->get("/moves/{$mob->id}/transporter")->assertOk()->assertSee('Collected from')->assertSee('<option value="I-Parc" selected>', false)
            ->assertSee('Site Pengerang')->assertSee('https://maps.app.goo.gl/abc?x=1&y=2')->assertSee('Copy for WhatsApp');
        $save($mob, ['place' => 'Nowhere'])->assertSessionHasErrors('place');
        $save($mob, ['place' => 'MMHE'])->assertSessionHasNoErrors();
        $this->assertSame('MMHE', $mob->fresh()->from_location);
        $save($mob, []); // a form without the field keeps it
        $this->assertSame('MMHE', $mob->fresh()->from_location);
        $this->assertSame($this->depot('I-Parc'), $m->fresh()->depot_id);
        $this->get("/rental/{$job->id}")->assertSee('Collected from MMHE');

        // DEMOB: a plan does not move the machine, and Mark done starts with it.
        $this->get("/moves/{$demob->id}/transporter")->assertSee('Deliver to')->assertDontSee('<option value="I-Parc" selected>', false);
        $save($demob, ['place' => 'MMHE'])->assertSessionHasNoErrors();
        $this->assertSame($this->depot('I-Parc'), $m->fresh()->depot_id);
        $this->get("/moves/{$demob->id}/done")->assertSee('<option value="'.$this->depot('MMHE').'" selected>', false);
        $this->put("/moves/{$demob->id}", $this->done(['depot' => $this->depot('MMHE')]))->assertSessionHasNoErrors();

        // Once done: another depot moves the machine, an empty one changes nothing.
        $save($demob, ['place' => 'Bukit Kemuning'])->assertSessionHasNoErrors();
        $this->assertSame($this->depot('Bukit Kemuning'), $m->fresh()->depot_id);
        $save($demob, ['place' => ''])->assertSessionHasNoErrors();
        $this->assertSame('Bukit Kemuning', $demob->fresh()->to_location);
    }

    public function test_collected_from_starts_empty_while_the_machine_is_out(): void
    {
        $m = $this->machine('I-Parc');
        Movement::create(['machine_id' => $m->id, 'kind' => 'mob', 'status' => 'done', 'done_at' => now()->subDay()]);
        $next = Movement::create(['machine_id' => $m->id, 'kind' => 'mob', 'status' => 'planned', 'planned_date' => today()->addWeek()]);
        $this->actingAs($this->person('logistics'))->get("/moves/{$next->id}/transporter")->assertOk()->assertDontSee('<option value="I-Parc" selected>', false);
    }

    public function test_cross_rent_machine_has_a_typed_place(): void
    {
        $m = $this->machine(null, 'cross_rent');
        $demob = $this->demob($m);
        $this->actingAs($this->person('logistics'));
        $this->get("/moves/{$demob->id}/transporter")->assertOk()->assertDontSee('Choose the depot')->assertSee('Type the place')->assertSee('No Google Maps link saved');
        $this->put("/moves/{$demob->id}/transporter", ['transport' => 'delivery', 'place' => 'Yard Klang'])->assertSessionHasNoErrors();
        $this->assertSame('Yard Klang', $demob->fresh()->to_location);
        $this->assertNull($m->fresh()->depot_id);
    }

    public function test_site_text_for_the_transport_message(): void
    {
        $job = new RentalJob(['site_name' => 'ISO TRAINING CENTER', 'site_address' => "Jalan 1,\r\nKlang"]);
        $this->assertSame('ISO TRAINING CENTER, Jalan 1, Klang', $job->siteText());
        $job->site_map_url = 'https://maps.app.goo.gl/abc';
        $this->assertSame('ISO TRAINING CENTER, https://maps.app.goo.gl/abc', $job->siteText());
    }
}
