<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Driver;
use App\Models\Machine;
use App\Models\Movement;
use App\Models\RentalJob;
use App\Models\Staff;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RentalAndMovesTest extends TestCase
{
    use DatabaseTransactions;

    private function person(string $role, array $overrides = []): Staff
    {
        $s = Staff::forceCreate(['name' => 'T '.$role, 'email' => $role.uniqid().'@equip-inc.com', 'role' => $role, 'active' => true, 'must_change_password' => false]);
        foreach ($overrides as $module => $level) {
            DB::table('staff_access')->insert(['staff_id' => $s->id, 'module' => $module, 'level' => $level]);
        }

        return $s;
    }

    private function machine(string $unit, ?string $lastPm = null): Machine
    {
        $m = Machine::forceCreate(['unit_id' => $unit.uniqid(), 'model' => 'GS-1930', 'machine_type' => 'scissor_lift', 'in_fleet' => true, 'current_hourmeter' => 100]);
        if ($lastPm) {
            DB::table('inspection_reports')->insert(['report_no' => 'PM-T-'.uniqid(), 'machine_id' => $m->id, 'machine_type' => 'scissor_lift',
                'kind' => 'pm', 'inspection_type' => 'First Quarterly', 'report_date' => $lastPm, 'hourmeter' => 90]);
        }

        return $m;
    }

    private function jobInput(Machine $m, array $extra = []): array
    {
        return array_merge([
            'client_name' => 'ACME TEST SDN BHD', 'machine_id' => $m->id, 'status' => 'confirmed',
            'start_date' => today()->addDays(2)->toDateString(), 'end_date' => today()->addDays(32)->toDateString(),
            'rental_type' => 'monthly', 'rate' => '2800', 'transport' => 'delivery', 'site_name' => 'Site A',
        ], $extra);
    }

    public function test_sales_creates_a_job_with_planned_mob_and_demob(): void
    {
        $sales = $this->person('sales');
        $m = $this->machine('SL', now()->subMonth()->toDateString());
        $res = $this->actingAs($sales)->post('/rental', $this->jobInput($m));
        $job = RentalJob::latest('id')->first();
        $res->assertRedirect("/rental/{$job->id}");

        $this->assertSame('ACME TEST SDN BHD', $job->client->name, 'new client created from typed name');
        $this->assertSame(['mob', 'demob'], $job->movements()->pluck('kind')->all());
        $this->assertEquals($job->start_date, $job->movements()->where('kind', 'mob')->first()->planned_date);
        $this->actingAs($sales)->get("/rental/{$job->id}")->assertOk()->assertSee($m->unit_id)->assertSee('RM 2,800.00 / month');
        $this->actingAs($sales)->get('/rental?tab=upcoming')->assertSee($m->unit_id);
    }

    public function test_machine_overdue_for_service_cannot_be_booked(): void
    {
        $sales = $this->person('sales');
        $m = $this->machine('OD', now()->subMonths(4)->toDateString());
        $this->actingAs($sales)->from('/rental/new')->post('/rental', $this->jobInput($m))
            ->assertRedirect('/rental/new')->assertSessionHasErrors(['machine_id' => 'This machine is overdue for service (due '.now()->subMonth()->format('j M Y').') and cannot be booked until it is serviced.']);
        $this->assertSame(0, RentalJob::where('machine_id', $m->id)->count());
        $this->actingAs($sales)->get('/rental/new')->assertSee('service overdue, cannot book');
    }

    public function test_double_booking_is_refused(): void
    {
        $sales = $this->person('sales');
        $m = $this->machine('DB');
        $this->actingAs($sales)->post('/rental', $this->jobInput($m))->assertSessionHasNoErrors();
        $this->actingAs($sales)->post('/rental', $this->jobInput($m, ['start_date' => today()->addDays(10)->toDateString()]))
            ->assertSessionHasErrors('machine_id');
        // A tentative booking on the same dates is allowed.
        $this->actingAs($sales)->post('/rental', $this->jobInput($m, ['status' => 'tentative']))->assertSessionHasNoErrors();
    }

    public function test_end_before_start_is_refused(): void
    {
        $this->actingAs($this->person('sales'))->post('/rental', $this->jobInput($this->machine('EB'), ['end_date' => today()->toDateString()]))
            ->assertSessionHasErrors('end_date');
    }

    public function test_on_rent_machine_falling_due_is_flagged_orange(): void
    {
        $m = $this->machine('OR', now()->subMonths(4)->toDateString());
        DB::statement('SET @skip_overdue_check = 1');
        $job = RentalJob::create(['machine_id' => $m->id, 'client_id' => Client::create(['name' => 'X CO'])->id, 'status' => 'confirmed',
            'start_date' => today()->subDays(5), 'end_date' => today()->addDays(20), 'rental_type' => 'monthly', 'rate' => 1000]);
        DB::statement('SET @skip_overdue_check = 0');
        $this->actingAs($this->person('sales'))->get('/rental?q='.$m->unit_id)->assertSee('job-card card due', false)->assertSee('Service due');
        $this->actingAs($this->person('sales'))->get("/rental/{$job->id}")->assertSee('Service overdue');
    }

    public function test_view_only_cannot_create_or_edit_and_no_access_cannot_see(): void
    {
        $viewer = $this->person('view_only');
        $this->actingAs($viewer)->get('/rental')->assertOk()->assertDontSee('+ New job');
        $this->actingAs($viewer)->get('/rental/new')->assertForbidden();
        $this->actingAs($viewer)->post('/rental', [])->assertForbidden();
        $none = $this->person('view_only', ['rental' => 'none', 'move' => 'none']);
        $this->actingAs($none)->get('/rental')->assertForbidden();
        $this->actingAs($none)->get('/mob')->assertForbidden();
    }

    public function test_logistics_marks_mob_done_with_hourmeter(): void
    {
        $sales = $this->person('sales');
        $m = $this->machine('MV');
        $this->actingAs($sales)->post('/rental', $this->jobInput($m, ['start_date' => today()->toDateString()]));
        $mob = Movement::where('machine_id', $m->id)->where('kind', 'mob')->first();
        $driver = Driver::create(['name' => 'Ali']);

        $log = $this->person('logistics');
        $this->actingAs($log)->get('/mob')->assertOk()->assertSee($m->unit_id)->assertSee('Mark done');
        $this->actingAs($sales)->get("/moves/{$mob->id}/done")->assertForbidden(); // sales has view only on MOB/DEMOB

        $this->actingAs($log)->from("/moves/{$mob->id}/done")->put("/moves/{$mob->id}", ['done_at' => now()->format('Y-m-d\TH:i'), 'transport' => 'delivery'])
            ->assertSessionHasErrors(['hourmeter', 'driver_id']);
        $this->actingAs($log)->put("/moves/{$mob->id}", ['done_at' => now()->format('Y-m-d\TH:i'), 'hourmeter' => '123.5', 'transport' => 'delivery', 'driver_id' => $driver->id])
            ->assertRedirect('/mob?tab=done');

        $mob->refresh();
        $this->assertSame('done', $mob->status);
        $this->assertSame(123.5, $m->fresh()->current_hourmeter);
        $this->actingAs($log)->get('/mob?tab=done')->assertSee('123.5 h');
    }

    public function test_editing_dates_moves_the_planned_demob(): void
    {
        $sales = $this->person('sales');
        $m = $this->machine('ED');
        $this->actingAs($sales)->post('/rental', $this->jobInput($m));
        $job = RentalJob::latest('id')->first();
        $newEnd = today()->addDays(60)->toDateString();
        $this->actingAs($sales)->put("/rental/{$job->id}", $this->jobInput($m, ['end_date' => $newEnd]))->assertRedirect("/rental/{$job->id}");
        $this->assertSame($newEnd, $job->movements()->where('kind', 'demob')->first()->planned_date->toDateString());
    }

    public function test_remarks_are_added(): void
    {
        $sales = $this->person('sales');
        $m = $this->machine('RM');
        $this->actingAs($sales)->post('/rental', $this->jobInput($m));
        $job = RentalJob::latest('id')->first();
        $this->actingAs($sales)->post("/rental/{$job->id}/remarks", ['body' => 'Client wants early demob'])->assertRedirect("/rental/{$job->id}");
        $this->actingAs($sales)->get("/rental/{$job->id}")->assertSee('Client wants early demob');
    }

    public function test_mob_marked_done_by_mistake_can_be_undone(): void
    {
        $sales = $this->person('sales');
        $m = $this->machine('UN', now()->subMonth()->toDateString()); // service report at 90 h
        $this->actingAs($sales)->post('/rental', $this->jobInput($m, ['start_date' => today()->toDateString()]));
        $mob = Movement::where('machine_id', $m->id)->where('kind', 'mob')->first();
        $log = $this->person('logistics');
        $this->actingAs($log)->put("/moves/{$mob->id}", ['done_at' => today()->addDay()->format('Y-m-d\TH:i'), 'hourmeter' => '150', 'transport' => 'self_collect'])
            ->assertSessionHas('undo', $mob->id);
        $this->actingAs($log)->get('/mob?tab=done')->assertSee('Undo');

        $this->actingAs($sales)->post("/moves/{$mob->id}/undo")->assertForbidden();
        $this->actingAs($log)->from('/mob?tab=done')->post("/moves/{$mob->id}/undo")->assertRedirect('/mob?tab=done')->assertSessionHas('status');

        $mob->refresh();
        $this->assertSame('planned', $mob->status);
        $this->assertNull($mob->done_at);
        $this->assertNull($mob->hourmeter);
        $this->assertSame(today()->toDateString(), $mob->job->fresh()->mob_date->toDateString());
        $this->assertEquals(90, $m->fresh()->current_hourmeter, 'hourmeter put back to the last reading on record');
        $this->assertStringContainsString('was undone', $mob->job->remarksLog()->latest('id')->first()->body);
        $this->actingAs($log)->post("/moves/{$mob->id}/undo")->assertNotFound(); // already planned

        $mob->update(['status' => 'done', 'done_at' => now()->subDays(30), 'hourmeter' => 160]);
        $this->actingAs($log)->post("/moves/{$mob->id}/undo")->assertSessionHas('error');
        $this->assertSame('done', $mob->fresh()->status, 'old history is not undone');
    }
}
