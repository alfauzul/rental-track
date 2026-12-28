<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\InspectionReport;
use App\Models\Machine;
use App\Models\Movement;
use App\Models\RentalJob;
use App\Models\ServiceCall;
use App\Models\ServiceTask;
use App\Models\Staff;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Deleting a machine from the fleet and restoring it (update-131). */
class DeleteMachineTest extends TestCase
{
    use DatabaseTransactions;

    private function person(string $role): Staff
    {
        return Staff::forceCreate(['name' => 'T '.$role, 'email' => $role.uniqid().'@equip-inc.com', 'role' => $role, 'active' => true, 'must_change_password' => false]);
    }

    private function machine(array $more = []): Machine
    {
        return Machine::forceCreate($more + ['unit_id' => 'DEL-'.uniqid(), 'model' => 'GS-1930', 'machine_type' => 'scissor_lift', 'ownership' => 'own_fleet', 'in_fleet' => true, 'hidden' => false]);
    }

    private function job(Machine $m, int $from, int $to, string $status = 'confirmed'): RentalJob
    {
        return RentalJob::forceCreate(['client_id' => Client::forceCreate(['name' => 'C '.uniqid()])->id, 'machine_id' => $m->id, 'status' => $status,
            'start_date' => today()->addDays($from), 'end_date' => today()->addDays($to), 'rental_type' => 'monthly', 'rate' => 3000, 'site_name' => 'Site']);
    }

    public function test_deleted_machine_leaves_the_lists_and_comes_back_when_restored(): void
    {
        $m = $this->machine();
        $this->actingAs($admin = $this->person('admin'));
        $this->get("/fleet/{$m->id}/edit")->assertOk()->assertSee('Delete machine')->assertSee('fleet/'.$m->id.'"', false);

        $this->delete("/fleet/{$m->id}")->assertRedirect(route('fleet'))->assertSessionHas('status');
        $this->assertDatabaseHas('machines', ['id' => $m->id, 'deleted_by' => $admin->name, 'hidden' => false]);

        $this->get('/fleet')->assertSee($m->unit_id.' deleted.'); // the message, once
        foreach (['/fleet?q='.$m->unit_id, '/fleet?tab=inactive', '/fleet/depots', '/rental/new?skip=1', '/schedule', '/service/calls/new', '/service/tasks/new', '/service/reports/new?kind=pm', '/service/due?tab=all'] as $page) {
            // The search word itself stays in the box, so look for the machine's link and its name as text.
            $html = $this->get($page)->assertOk()->getContent();
            $this->assertStringNotContainsString('fleet/'.$m->id.'"', $html, $page);
            $this->assertStringNotContainsString('>'.$m->unit_id, $html, $page);
        }
        $this->get('/fleet?tab=deleted')->assertOk()->assertSee($m->unit_id)->assertSee('by '.$admin->name);
        $this->get("/fleet/{$m->id}")->assertOk()->assertSee('Deleted from the fleet on')->assertSee('Restore')->assertDontSee("fleet/{$m->id}/edit")->assertDontSee('See on the schedule')->assertDontSee('+ Task');
        $this->get("/fleet/{$m->id}/edit")->assertNotFound();
        $this->post('/service/tasks', ['machine_id' => $m->id, 'item' => 'x'])->assertSessionHasErrors('machine_id');
        $this->post('/service/reports', ['machine_id' => $m->id])->assertSessionHasErrors('machine_id');

        $this->post("/fleet/{$m->id}/restore")->assertRedirect(route('fleet.show', $m));
        $this->assertNull($m->fresh()->deleted_at);
        $this->get('/fleet')->assertSee($m->unit_id);
    }

    public function test_history_keeps_the_deleted_machine(): void
    {
        $m = $this->machine();
        $job = $this->job($m, -40, -20);
        $call = ServiceCall::create(['machine_id' => $m->id, 'reported_at' => now()->subDays(30), 'issue' => 'Leak', 'closed' => true]);
        $task = ServiceTask::create(['machine_id' => $m->id, 'item' => 'Paint', 'done' => true, 'added_at' => now()->subDays(30), 'done_at' => now()]);
        $report = InspectionReport::forceCreate(['report_no' => 'PM-'.uniqid(), 'kind' => 'pm', 'status' => 'completed', 'machine_id' => $m->id, 'machine_type' => 'scissor_lift', 'inspection_type' => 'quarterly', 'report_date' => now()->subDays(30)]);
        $this->actingAs($this->person('admin'));
        $this->delete("/fleet/{$m->id}")->assertSessionHas('status');

        foreach (["/rental/{$job->id}", "/service/calls/{$call->id}", "/service/calls/{$call->id}/edit", "/service/tasks/{$task->id}", "/service/reports/{$report->id}", '/search?q='.$m->unit_id] as $page) {
            $this->get($page)->assertOk()->assertSee($m->unit_id);
        }
        $this->get('/search?q='.$m->unit_id)->assertSee($job->number());
        // The past records can still be corrected.
        $this->put("/service/calls/{$call->id}", ['machine_id' => $m->id, 'reported_at' => now()->format('Y-m-d\TH:i'), 'issue' => 'Oil leak'])->assertSessionHasNoErrors();
        $this->put("/service/tasks/{$task->id}", ['machine_id' => $m->id, 'item' => 'Paint boom'])->assertSessionHasNoErrors();
        $this->assertSame('Paint boom', $task->fresh()->item);
    }

    public function test_machine_with_open_work_or_bookings_is_not_deleted(): void
    {
        $this->actingAs($this->person('admin'));
        $open = [
            'on rental now' => fn ($m) => $this->job($m, -5, 5),
            'upcoming' => fn ($m) => $this->job($m, 5, 10),
            'tentative' => fn ($m) => $this->job($m, 5, 10, 'tentative'),
            'DEMOB not done' => function ($m) {
                $j = $this->job($m, -20, -5);
                Movement::create(['job_id' => $j->id, 'machine_id' => $m->id, 'kind' => 'demob', 'status' => 'planned', 'planned_date' => today()->subDays(5)]);
            },
            'open service call' => fn ($m) => ServiceCall::create(['machine_id' => $m->id, 'reported_at' => now(), 'issue' => 'Leak', 'closed' => false]),
            'open workshop task' => fn ($m) => ServiceTask::create(['machine_id' => $m->id, 'item' => 'Paint', 'done' => false, 'added_at' => now()]),
            'unfinished service report' => fn ($m) => InspectionReport::forceCreate(['report_no' => 'PM-'.uniqid(), 'kind' => 'pm', 'status' => 'draft', 'machine_id' => $m->id, 'machine_type' => 'scissor_lift', 'inspection_type' => 'quarterly', 'report_date' => now()]),
        ];
        foreach ($open as $what => $make) {
            $m = $this->machine();
            $make($m);
            $this->assertCount(1, $m->deleteBlockers(), $what);
            $this->get("/fleet/{$m->id}/edit")->assertOk()->assertSee('Not possible yet');
            $this->delete("/fleet/{$m->id}")->assertRedirect(route('fleet.edit', $m))->assertSessionHas('error');
            $this->assertNull($m->fresh()->deleted_at, $what);
        }
        $m = $this->machine();
        $this->job($m, 5, 10, 'cancelled');
        $this->assertSame([], $m->deleteBlockers());
    }

    public function test_only_people_who_can_edit_machines_delete_and_restore(): void
    {
        $m = $this->machine();
        $this->actingAs($this->person('service'));
        $this->delete("/fleet/{$m->id}")->assertForbidden();
        $m->delete();
        $this->post("/fleet/{$m->id}/restore")->assertForbidden();
        $this->get('/fleet?tab=deleted')->assertOk()->assertDontSee($m->unit_id)->assertDontSee('Deleted');
        $this->get("/fleet/{$m->id}")->assertOk()->assertDontSee('Restore');
    }

    public function test_id_of_a_deleted_machine_points_to_restore_and_its_depot_can_be_removed(): void
    {
        $depot = DB::table('depots')->insertGetId(['name' => 'Yard '.uniqid()]);
        $m = $this->machine(['depot_id' => $depot]);
        $m->delete();
        $this->actingAs($this->person('admin'));
        $this->post('/fleet', ['unit_id' => $m->unit_id, 'machine_type' => 'scissor_lift', 'ownership' => 'own_fleet', 'active' => 1])
            ->assertSessionHasErrors(['unit_id' => 'A deleted machine has this ID. Restore it from Fleet > Deleted.']);
        $this->delete('/settings/depots/'.$depot);
        $this->assertDatabaseMissing('depots', ['id' => $depot]);
        $this->assertNull(Machine::withTrashed()->find($m->id)->depot_id);
    }
}
