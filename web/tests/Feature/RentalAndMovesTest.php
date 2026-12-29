<?php

namespace Tests\Feature;

use App\Billing\Billing;
use App\Models\BackCharge;
use App\Models\BillingLine;
use App\Models\Client;
use App\Models\Driver;
use App\Models\Machine;
use App\Models\Movement;
use App\Models\RentalJob;
use App\Models\Staff;
use Carbon\CarbonImmutable;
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
        // A fresh PDI: rental ready (update-60).
        DB::table('inspection_reports')->insert(['report_no' => 'PDI-T-'.uniqid(), 'machine_id' => $m->id, 'machine_type' => 'scissor_lift',
            'kind' => 'pdi', 'status' => 'completed', 'report_date' => now()]);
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

    public function test_machine_with_pm_overdue_can_be_booked_and_is_flagged(): void
    {
        $sales = $this->person('sales');
        $m = $this->machine('OD', now()->subMonths(4)->toDateString());
        $this->actingAs($sales)->get('/rental/new?skip=1')->assertSee('PM overdue')->assertDontSee('cannot book');
        $this->actingAs($sales)->post('/rental', $this->jobInput($m))->assertSessionHasNoErrors();
        $job = RentalJob::where('machine_id', $m->id)->firstOrFail();
        $this->actingAs($sales)->get('/rental?tab=upcoming&q='.$m->unit_id)->assertSee('class="due"', false)->assertSee('PM overdue');
        $this->actingAs($sales)->get("/rental/{$job->id}")->assertSee('Plan the PM at site');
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
        $job = RentalJob::create(['machine_id' => $m->id, 'client_id' => Client::create(['name' => 'X CO'])->id, 'status' => 'confirmed',
            'start_date' => today()->subDays(5), 'end_date' => today()->addDays(20), 'rental_type' => 'monthly', 'rate' => 1000]);
        $this->actingAs($this->person('sales'))->get('/rental?q='.$m->unit_id)->assertSee('class="due"', false)->assertSee('PM overdue');
        $this->actingAs($this->person('sales'))->get("/rental/{$job->id}")->assertSee('PM overdue');
    }

    public function test_view_only_cannot_create_or_edit_and_no_access_cannot_see(): void
    {
        $viewer = $this->person('view_only');
        $this->actingAs($viewer)->get('/rental')->assertOk()->assertDontSee('+ New job');
        $this->actingAs($viewer)->get('/rental/new')->assertForbidden();
        $this->actingAs($viewer)->post('/rental', [])->assertForbidden();
        $none = $this->person('view_only', ['rental' => 'none', 'move' => 'none', 'service' => 'none']);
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
        $this->actingAs($this->person('sales', ['service' => 'none']))->get("/moves/{$mob->id}/done")->assertForbidden(); // MOB/DEMOB View alone is not enough

        $this->actingAs($log)->get("/moves/{$mob->id}/done")->assertOk()->assertDontSee('name="driver_id"', false)->assertDontSee('name="transport"', false);
        $this->actingAs($log)->from("/moves/{$mob->id}/done")->put("/moves/{$mob->id}", ['done_at' => now()->format('Y-m-d\TH:i')])
            ->assertSessionHasErrors(['hourmeter']);
        $this->actingAs($log)->put("/moves/{$mob->id}", ['done_at' => now()->format('Y-m-d\TH:i'), 'hourmeter' => '123.5'])
            ->assertRedirect('/mob?tab=done');

        $mob->refresh();
        $this->assertSame('done', $mob->status);
        $this->assertSame(123.5, $m->fresh()->current_hourmeter);
        $this->actingAs($log)->get('/mob?tab=done')->assertSee('123.5 h');
    }

    public function test_new_job_starts_with_availability_by_model(): void
    {
        $sales = $this->person('sales');
        $model = 'AV-'.uniqid();
        $ready = $this->machine('AR', now()->subMonth()->toDateString());
        $overdue = $this->machine('AO', now()->subMonths(5)->toDateString());
        $rented = $this->machine('AN', now()->subMonth()->toDateString());
        $other = $this->machine('AX', now()->subMonth()->toDateString());
        foreach ([$ready, $overdue, $rented] as $m) {
            $m->update(['model' => $model]);
        }
        $start = today()->addDays(5);
        $this->actingAs($sales)->post('/rental', $this->jobInput($rented, ['start_date' => today()->toDateString(), 'end_date' => $start->copy()->addDays(10)->toDateString()]));
        $booked = RentalJob::latest('id')->first();

        $this->actingAs($sales)->get('/rental/new')->assertOk()->assertSee('Check availability')->assertDontSee('name="client_name"', false);
        $res = $this->actingAs($sales)->get('/rental/new?'.http_build_query(['start' => $start->toDateString(), 'end' => $start->copy()->addDays(20)->toDateString(), 'model' => $model]));
        DB::table('service_tasks')->insert(['machine_id' => $overdue->id, 'item' => 'Fix hose', 'done' => false]);
        $res = $this->actingAs($sales)->get('/rental/new?'.http_build_query(['start' => $start->toDateString(), 'end' => $start->copy()->addDays(20)->toDateString(), 'model' => $model]));
        $res->assertOk()->assertSeeInOrder([$ready->unit_id, 'In service', $overdue->unit_id, 'PM overdue', 'Open workshop task', 'On rental', $rented->unit_id, $booked->number(), 'Free from '.$start->copy()->addDays(11)->format('j M Y')])
            ->assertDontSee('<strong>'.$other->unit_id.'</strong>', false)
            ->assertSee('1 rental ready, 1 in service, 1 on rental');
        // Own fleet by default; cross rent only when chosen.
        $cross = $this->machine('CR', now()->subMonth()->toDateString());
        $cross->update(['model' => $model, 'ownership' => 'cross_rent']);
        $q = ['start' => $start->toDateString(), 'end' => $start->copy()->addDays(20)->toDateString(), 'model' => $model];
        $this->actingAs($sales)->get('/rental/new?'.http_build_query($q))->assertDontSee('<strong>'.$cross->unit_id.'</strong>', false);
        $this->actingAs($sales)->get('/rental/new?'.http_build_query($q + ['owner' => 'cross_rent']))->assertSee('<strong>'.$cross->unit_id.'</strong>', false)->assertDontSee('<strong>'.$ready->unit_id.'</strong>', false);
        $this->actingAs($sales)->get('/rental/new?'.http_build_query($q + ['owner' => 'cross_rent', 'view' => 'calendar']))->assertSee($cross->unit_id)->assertDontSee('<strong>'.$ready->unit_id.'</strong>', false);
        $this->actingAs($sales)->get('/schedule?model='.urlencode($model))->assertSee('<strong>'.$ready->unit_id.'</strong>', false)->assertDontSee('<strong>'.$cross->unit_id.'</strong>', false);
        $this->actingAs($sales)->get('/schedule?owner=cross_rent&model='.urlencode($model))->assertSee('<strong>'.$cross->unit_id.'</strong>', false)->assertDontSee('<strong>'.$ready->unit_id.'</strong>', false);
        $cross->update(['hidden' => true]);
        // Inactive machines are left out.
        $ready->update(['hidden' => true]);
        $this->actingAs($sales)->get('/rental/new?'.http_build_query(['start' => $start->toDateString(), 'end' => $start->copy()->addDays(20)->toDateString(), 'model' => $model]))
            ->assertDontSee('<strong>'.$ready->unit_id.'</strong>', false)->assertSee('0 rental ready');
        $ready->update(['hidden' => false]);

        // Book opens the form with the machine and dates filled in.
        $this->actingAs($sales)->get('/rental/new?'.http_build_query(['machine' => $ready->id, 'start' => $start->toDateString(), 'end' => $start->copy()->addDays(20)->toDateString()]))
            ->assertOk()->assertSee('name="client_name"', false)
            ->assertSee('value="'.$ready->id.'" selected', false)
            ->assertSee('value="'.$start->toDateString().'"', false);
    }

    public function test_rental_ready_only(): void
    {
        $sales = $this->person('sales');
        $model = 'RR-'.uniqid();
        [$ready, $task, $onRent, $full] = array_map(fn ($p) => $this->machine($p, now()->subMonth()->toDateString()), ['RA', 'RT', 'RO', 'RF']);
        foreach ([$ready, $task, $onRent, $full] as $m) {
            $m->update(['model' => $model]);
        }
        DB::table('service_tasks')->insert(['machine_id' => $task->id, 'item' => 'Fix hose', 'done' => false]);
        $day = fn (int $n) => today()->addDays($n)->toDateString();
        $book = fn ($m, $s, $e) => $this->actingAs($sales)->post('/rental', $this->jobInput($m, ['start_date' => $s, 'end_date' => $e]))->assertSessionHasNoErrors();
        $book($onRent, $day(0), $day(5));
        $book($full, $day(0), $day(20));
        $book($full, $day(21), $day(120));
        $sees = function (string $url, array $query, array $units) use ($sales, $ready, $task, $onRent, $full) {
            $res = $this->actingAs($sales)->get($url.'?'.http_build_query($query))->assertOk();
            foreach ([$ready, $task, $onRent, $full] as $m) {
                $tag = '<strong>'.$m->unit_id.'</strong>';
                in_array($m, $units, true) ? $res->assertSee($tag, false) : $res->assertDontSee($tag, false);
            }

            return $res;
        };

        $sees('/schedule', ['model' => $model], [$ready, $task, $onRent, $full]);
        $sees('/schedule', ['model' => $model, 'ready' => 1], [$ready])->assertSee('1 own fleet machines rental ready today')->assertSee('ready=1', false);
        $this->actingAs($sales)->get('/schedule')->assertDontSee('name="free"', false);

        // New job: rental ready for the period asked, in the list and in the calendar.
        $now = ['start' => $day(0), 'end' => $day(3), 'model' => $model, 'ready' => 1];
        $later = ['start' => $day(10), 'end' => $day(15), 'model' => $model, 'ready' => 1];
        $sees('/rental/new', $now, [$ready])->assertSee('1 rental ready, 1 in service, 2 on rental. Showing rental ready only.');
        $sees('/rental/new', $now + ['view' => 'calendar'], [$ready]);
        $sees('/rental/new', $later, [$ready, $onRent]);
        $sees('/rental/new', $later + ['view' => 'calendar'], [$ready, $onRent]);
    }

    public function test_gap_before_next_rental_is_bookable_and_schedule_shows_bars(): void
    {
        $sales = $this->person('sales');
        $m = $this->machine('GP', now()->subMonth()->toDateString());
        $m->update(['model' => 'GAP-'.uniqid()]);
        $nextStart = today()->addDays(13);
        $this->actingAs($sales)->post('/rental', $this->jobInput($m, ['start_date' => $nextStart->toDateString(), 'end_date' => $nextStart->copy()->addDays(20)->toDateString()]));
        $later = RentalJob::latest('id')->first();

        // A shorter rental that ends before the next one: the machine is ready, with a note.
        $this->actingAs($sales)->get('/rental/new?'.http_build_query(['start' => today()->addDays(3)->toDateString(), 'end' => today()->addDays(8)->toDateString(), 'model' => $m->model]))
            ->assertSee('Rental ready')->assertSee('Next rental from '.$nextStart->format('j M Y'))->assertSee('1 rental ready');
        $this->actingAs($sales)->post('/rental', $this->jobInput($m, ['start_date' => today()->addDays(3)->toDateString(), 'end_date' => today()->addDays(8)->toDateString()]))
            ->assertSessionHasNoErrors();
        // Overlapping the next one is refused.
        $this->actingAs($sales)->post('/rental', $this->jobInput($m, ['start_date' => today()->addDays(10)->toDateString(), 'end_date' => today()->addDays(15)->toDateString()]))
            ->assertSessionHasErrors('machine_id');

        $this->actingAs($sales)->get('/schedule?'.http_build_query(['model' => $m->model]))->assertOk()
            ->assertSee($m->unit_id)->assertSee($later->number())->assertSee('class="g-bar confirmed', false);
        $this->actingAs($sales)->get('/schedule?weeks=12&type=scissor_lift&q='.urlencode($m->unit_id))->assertOk()->assertSee($m->unit_id);
        $this->actingAs($sales)->get('/schedule?from=not-a-date')->assertOk();
        // Availability step, calendar view: same chart with the period band.
        $this->actingAs($sales)->get('/rental/new?'.http_build_query(['start' => today()->addDays(3)->toDateString(), 'end' => today()->addDays(8)->toDateString(), 'model' => $m->model, 'view' => 'calendar']))
            ->assertOk()->assertSee('class="g-period"', false)->assertSee($m->unit_id)->assertSee('Your rental period')->assertSee('view-toggle', false);
        $this->actingAs($sales)->get('/rental/new?'.http_build_query(['start' => today()->addDays(3)->toDateString(), 'end' => today()->addDays(8)->toDateString(), 'model' => $m->model]))
            ->assertOk()->assertDontSee('class="g-period"', false)->assertSee('On rental');
        // Links on the page carry their own values: toggle, Book from, schedule Earlier/Later.
        $list = $this->actingAs($sales)->get('/rental/new?'.http_build_query(['start' => today()->addDays(3)->toDateString(), 'end' => today()->addDays(8)->toDateString(), 'model' => $m->model]))->getContent();
        $this->assertStringContainsString('view=calendar', $list);
        $this->assertStringContainsString('start='.today()->addDays(9)->toDateString(), $list); // Book from the day after the gap job
        $sched = $this->actingAs($sales)->get('/schedule?from='.today()->toDateString())->getContent();
        $this->assertStringContainsString('from='.today()->startOfWeek()->addWeeks(4)->toDateString(), $sched);
    }

    public function test_rental_list_sorts_by_logged_date_and_columns_and_shows_pma(): void
    {
        $sales = $this->person('sales');
        $a = $this->machine('SA'); $a->update(['unit_id' => 'AAA-'.uniqid(), 'pma_expiry' => today()->subDay()]);
        $b = $this->machine('SB'); $b->update(['unit_id' => 'ZZZ-'.uniqid(), 'pma_expiry' => today()->addDays(10)]);
        $this->actingAs($sales)->post('/rental', $this->jobInput($b, ['start_date' => today()->toDateString()]));
        $jb = RentalJob::latest('id')->first();
        $jb->update(['created_at' => now()->subDays(3)]);
        $this->actingAs($sales)->post('/rental', $this->jobInput($a, ['start_date' => today()->toDateString()]));
        $ja = RentalJob::latest('id')->first();
        $ja->update(['created_at' => now()->subDays(5)]);

        // Default: newest logged first.
        $this->actingAs($sales)->get('/rental?q=Site+A')->assertOk()->assertSeeInOrder([$b->unit_id, $a->unit_id])
            ->assertSee('class="sort-h"', false)->assertSee('Logged')
            ->assertSee('PMA expired')->assertSee('PMA near expiry');
        $this->actingAs($sales)->get('/rental?q=Site+A&sort=logged&dir=asc')->assertSeeInOrder([$a->unit_id, $b->unit_id]);
        $this->actingAs($sales)->get('/rental?q=Site+A&sort=unit&dir=desc')->assertSeeInOrder([$b->unit_id, $a->unit_id]);
        $this->actingAs($sales)->get('/rental?q=Site+A&sort=unit&dir=asc')->assertSeeInOrder([$a->unit_id, $b->unit_id]);
        $this->actingAs($sales)->get('/rental?sort=bogus')->assertOk();
        $this->actingAs($sales)->get("/rental/{$ja->id}")->assertSee('PMA expired');
    }

    public function test_delete_upcoming_job_sales_pic_admin_only_and_check_by_machine_id(): void
    {
        $sales = $this->person('sales');
        $m = $this->machine('DL', now()->subMonth()->toDateString());
        $this->actingAs($sales)->post('/rental', $this->jobInput($m, ['start_date' => today()->addDays(5)->toDateString(), 'end_date' => today()->addDays(12)->toDateString(), 'sales_pic' => 'Typed Name']));
        $job = RentalJob::latest('id')->first();
        $this->assertSame($sales->name, $job->sales_pic); // the creator, whatever was typed

        // Check by machine ID.
        $this->actingAs($sales)->get('/rental/new?'.http_build_query(['start' => today()->addDays(20)->toDateString(), 'end' => today()->addDays(25)->toDateString(), 'unit' => $m->unit_id]))
            ->assertOk()->assertSee($m->unit_id)->assertSee('1 rental ready, 0 in service, 0 on rental');
        $this->actingAs($sales)->get('/rental/new?'.http_build_query(['start' => today()->addDays(20)->toDateString(), 'end' => today()->addDays(25)->toDateString(), 'unit' => $m->unit_id, 'view' => 'calendar']))
            ->assertOk()->assertSee($m->unit_id)->assertSee('1 machines');

        // Sales PIC is kept unless an admin changes it.
        $input = $this->jobInput($m, ['start_date' => $job->start_date->toDateString(), 'end_date' => $job->end_date->toDateString(), 'sales_pic' => 'Someone Else', 'status' => 'confirmed']);
        $this->actingAs($sales)->put("/rental/{$job->id}", $input);
        $this->assertSame($sales->name, $job->fresh()->sales_pic);
        $this->actingAs($sales)->get("/rental/{$job->id}/edit")->assertSee('Only an admin can change the sales PIC')->assertSee('Delete job');
        $admin = $this->person('admin');
        $this->actingAs($admin)->put("/rental/{$job->id}", $input);
        $this->assertSame('Someone Else', $job->fresh()->sales_pic);

        // Upcoming: its sales PIC can delete it; its planned moves go too. An admin can delete any job (DeleteRentalJobTest).
        $this->actingAs($this->person('view_only'))->delete("/rental/{$job->id}")->assertForbidden();
        $this->actingAs($admin)->get("/rental/{$job->id}/edit")->assertSee('Delete job');
        $this->actingAs($sales)->delete("/rental/{$job->id}")->assertSessionHas('error');
        $job->fresh()->update(['sales_pic' => $sales->name]);
        $this->actingAs($sales)->delete("/rental/{$job->id}")->assertRedirect('/rental?tab=upcoming');
        $this->assertNotNull($job->fresh()->deleted_at);
        $this->assertSame(0, Movement::live()->where('job_id', $job->id)->count());
        $this->actingAs($sales)->get("/rental/{$job->id}")->assertOk()->assertSee('This job was deleted on')->assertDontSee('Edit job');

        // A job on rent can't be deleted.
        $this->actingAs($sales)->post('/rental', $this->jobInput($m, ['start_date' => today()->toDateString(), 'end_date' => today()->addDays(3)->toDateString()]));
        $running = RentalJob::latest('id')->first();
        $this->actingAs($sales)->get("/rental/{$running->id}/edit")->assertDontSee('Delete job');
        $this->actingAs($sales)->delete("/rental/{$running->id}")->assertSessionHas('error');
        $this->assertNull($running->fresh()->deleted_at);
    }

    public function test_transporter_from_lists_or_typed_in(): void
    {
        $sales = $this->person('sales');
        $m = $this->machine('TR');
        $this->actingAs($sales)->post('/rental', $this->jobInput($m));
        $job = RentalJob::latest('id')->first();
        $mob = Movement::where('job_id', $job->id)->where('kind', 'mob')->first();
        $driver = Driver::create(['name' => 'Ali Bin Abu']);
        $vehicle = \App\Models\Vehicle::create(['plate_no' => 'WXY 1234', 'vehicle_type' => 'Lorry']);
        $log = $this->person('logistics');

        $this->actingAs($log)->get("/rental/{$job->id}")->assertSee('+ Transporter');
        $this->actingAs($sales)->get("/moves/{$mob->id}/transporter")->assertForbidden();
        $this->actingAs($log)->get("/moves/{$mob->id}/transporter")->assertOk()->assertSee('Ali Bin Abu')->assertSee('WXY 1234');

        // Picked from the lists (case and spaces don't matter).
        $this->actingAs($log)->put("/moves/{$mob->id}/transporter", ['transport' => 'delivery', 'driver' => 'ali bin abu', 'vehicle' => 'wxy1234'])
            ->assertRedirect("/rental/{$job->id}");
        $mob->refresh();
        $this->assertSame($driver->id, $mob->driver_id);
        $this->assertSame($vehicle->id, $mob->vehicle_id);
        $this->assertNull($mob->driver_name);
        $this->actingAs($log)->get("/rental/{$job->id}")->assertSee('Delivery by us · Ali Bin Abu · WXY 1234');

        // Not in the lists: kept as typed.
        $this->actingAs($log)->put("/moves/{$mob->id}/transporter", ['transport' => 'delivery', 'driver' => 'Ah Seng (hired)', 'vehicle' => 'JQK 88']);
        $mob->refresh();
        $this->assertNull($mob->driver_id);
        $this->assertSame('Ah Seng (hired)', $mob->driver_name);
        $this->assertSame('JQK 88', $mob->vehicle_no);
        $this->actingAs($log)->get('/mob?tab=upcoming')->assertSee('Ah Seng (hired)');

        // Client self-collect: driver and vehicle may stay empty.
        $this->actingAs($log)->put("/moves/{$mob->id}/transporter", ['transport' => 'self_collect', 'driver' => '', 'vehicle' => ''])->assertSessionHasNoErrors();
        $mob->refresh();
        $this->assertSame('self_collect', $mob->transport);
        $this->assertNull($mob->driver_name);
        $this->assertNull($mob->vehicle_id);
    }

    public function test_only_sales_pic_changes_dates_and_demob_follows(): void
    {
        $sales = $this->person('sales');
        $m = $this->machine('ED');
        $this->actingAs($sales)->post('/rental', $this->jobInput($m, ['sales_pic' => $sales->name]));
        $job = RentalJob::latest('id')->first();
        $oldEnd = $job->end_date->toDateString();

        // The edit form no longer changes dates.
        $this->actingAs($sales)->put("/rental/{$job->id}", $this->jobInput($m, ['end_date' => today()->addDays(90)->toDateString()]));
        $this->assertSame($oldEnd, $job->fresh()->end_date->toDateString());
        $this->actingAs($sales)->get("/rental/{$job->id}/edit")->assertSee('dlg-end', false);

        $other = $this->person('sales');
        $other->forceFill(['name' => 'Other Sales'])->save();
        $this->actingAs($other)->get("/rental/{$job->id}/edit")->assertDontSee('dlg-end', false);
        $this->actingAs($other)->post("/rental/{$job->id}/dates", ['field' => 'end', 'date' => today()->addDays(60)->toDateString()])->assertForbidden();

        $newEnd = today()->addDays(60)->toDateString();
        $this->actingAs($sales)->post("/rental/{$job->id}/dates", ['field' => 'end', 'date' => $newEnd])->assertRedirect("/rental/{$job->id}/edit")->assertSessionHas('status');
        $this->assertSame($newEnd, $job->fresh()->end_date->toDateString());
        $this->assertSame($newEnd, $job->movements()->where('kind', 'demob')->first()->planned_date->toDateString());
        $this->assertStringContainsString('autogenerated remarks : The end date was changed', $job->remarksLog()->latest('id')->first()->body);

        $newStart = today()->addDays(5)->toDateString();
        $this->actingAs($sales)->post("/rental/{$job->id}/dates", ['field' => 'start', 'date' => $newStart])->assertSessionHas('status');
        $this->assertSame($newStart, $job->movements()->where('kind', 'mob')->first()->planned_date->toDateString());

        // Earlier end needs the confirm.
        $this->actingAs($sales)->post("/rental/{$job->id}/dates", ['field' => 'end', 'date' => today()->addDays(20)->toDateString()])->assertSessionHas('error');
        $this->assertSame($newEnd, $job->fresh()->end_date->toDateString());
        $this->actingAs($sales)->post("/rental/{$job->id}/dates", ['field' => 'end', 'date' => today()->toDateString(), 'confirm_early' => '1'])->assertSessionHas('error'); // before start
    }

    public function test_remark_is_edited_by_author_or_admin_only(): void
    {
        $sales = $this->person('sales');
        $m = $this->machine('RE');
        $this->actingAs($sales)->post('/rental', $this->jobInput($m));
        $job = RentalJob::latest('id')->first();
        $this->actingAs($sales)->post("/rental/{$job->id}/remarks", ['body' => 'First note']);
        $remark = $job->remarksLog()->latest('id')->first();

        $this->actingAs($sales)->put("/rental/{$job->id}/remarks/{$remark->id}", ['body' => 'First note, updated'])->assertRedirect("/rental/{$job->id}");
        $this->assertSame('First note, updated', $remark->fresh()->body);
        $this->assertNotNull($remark->fresh()->edited_at);
        $this->actingAs($sales)->get("/rental/{$job->id}")->assertSee('First note, updated')->assertSee('edited');

        $other = $this->person('sales');
        $other->forceFill(['name' => 'Other Sales'])->save();
        $this->actingAs($other)->put("/rental/{$job->id}/remarks/{$remark->id}", ['body' => 'hack'])->assertForbidden();
        $this->actingAs($this->person('admin'))->put("/rental/{$job->id}/remarks/{$remark->id}", ['body' => 'Admin fix'])->assertRedirect();
        $this->assertSame('Admin fix', $remark->fresh()->body);
    }

    public function test_backcharge_added_from_the_rental_job(): void
    {
        $sales = $this->person('sales'); // back charge: edit
        $m = $this->machine('BC');
        $this->actingAs($sales)->post('/rental', $this->jobInput($m));
        $job = RentalJob::latest('id')->first();
        $this->actingAs($sales)->get("/rental/{$job->id}")->assertSee('+ Backcharge')->assertDontSee('+ Invoice');
        $this->actingAs($sales)->get('/back-charges/new?job='.$job->number())->assertOk()->assertSee($job->number());
        $this->actingAs($sales)->post('/back-charges', ['job' => $job->number(), 'amount' => '850', 'sales_remarks' => 'Tyre damage', 'issued' => '0'])->assertRedirect();
        $b = BackCharge::where('job_id', $job->id)->firstOrFail();
        $this->assertSame($m->unit_id, $b->machine_unit_id);
        $this->actingAs($sales)->get("/rental/{$job->id}")->assertSee('Tyre damage');
        $this->actingAs($sales)->get("/back-charges/{$b->id}")->assertOk()->assertSee('View Backcharge')->assertSee('850.00');
        $this->actingAs($sales)->put("/back-charges/{$b->id}", ['amount' => '850', 'sales_remarks' => 'Tyre damage', 'issued' => '1'])->assertSessionHasErrors(['invoice_no', 'invoice_date']);
        $this->actingAs($sales)->put("/back-charges/{$b->id}", ['amount' => '850', 'sales_remarks' => 'Tyre damage', 'issued' => '1', 'invoice_no' => 'TIV-BC1', 'invoice_date' => today()->toDateString()]);
        $this->assertTrue($b->fresh()->issued);
        $this->assertSame($sales->name, $b->fresh()->issued_by);
        $this->actingAs($sales)->delete("/back-charges/{$b->id}")->assertSessionHas('error'); // invoiced
        $this->actingAs($this->person('logistics'))->get("/back-charges/{$b->id}")->assertForbidden();
        $this->actingAs($this->person('service'))->post('/back-charges', ['job' => $job->number(), 'amount' => '1', 'sales_remarks' => 'x', 'issued' => '0'])->assertForbidden();
    }

    public function test_mob_and_demob_lists_are_tables(): void
    {
        $sales = $this->person('sales');
        $m = $this->machine('TB');
        $this->actingAs($sales)->post('/rental', $this->jobInput($m, ['start_date' => today()->toDateString()]));
        $log = $this->person('logistics');
        $this->actingAs($log)->get('/mob')->assertOk()->assertSee('<table class="jobs', false)->assertSee($m->unit_id);
        $this->actingAs($log)->get('/demob?tab=upcoming')->assertOk();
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
        $this->actingAs($log)->put("/moves/{$mob->id}", ['done_at' => today()->addDay()->format('Y-m-d\TH:i'), 'hourmeter' => '150'])
            ->assertSessionHas('undo', $mob->id);
        $this->actingAs($log)->get('/mob?tab=done')->assertSee('Undo');

        $noService = $this->person('sales', ['service' => 'none']);
        $this->actingAs($noService)->get('/mob?tab=done')->assertOk()->assertDontSee('Undo');
        $this->actingAs($noService)->post("/moves/{$mob->id}/undo")->assertForbidden();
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

    public function test_anyone_with_service_access_marks_moves_done_and_undoes_them(): void
    {
        $m = $this->machine('SV');
        $this->actingAs($this->person('sales'))->post('/rental', $this->jobInput($m, ['start_date' => today()->toDateString()]));
        $mob = Movement::where('machine_id', $m->id)->where('kind', 'mob')->first();

        // Service at View or Edit is enough, also with no MOB/DEMOB access at all.
        foreach ([['view', 'view'], ['edit', 'view'], ['view', 'none'], ['edit', 'none']] as [$service, $move]) {
            $p = $this->person('view_only', ['service' => $service, 'move' => $move]);
            $this->actingAs($p)->get('/mob')->assertOk()->assertSee(route('moves.edit', $mob));
            $this->actingAs($p)->get('/demob')->assertOk();
            $this->actingAs($p)->get("/rental/{$mob->job_id}")->assertOk()->assertSee(route('moves.edit', $mob))->assertDontSee(route('moves.transport', $mob));
            $this->actingAs($p)->get("/moves/{$mob->id}/done")->assertOk();
            $this->actingAs($p)->put("/moves/{$mob->id}", ['done_at' => now()->format('Y-m-d\TH:i'), 'hourmeter' => '150'])->assertSessionHas('undo', $mob->id);
            $this->assertSame('done', $mob->fresh()->status);
            $this->actingAs($p)->get('/mob?tab=done')->assertSee(route('moves.undo', $mob));
            $this->actingAs($p)->get("/rental/{$mob->job_id}")->assertSee(route('moves.undo', $mob));
            $this->actingAs($p)->post("/moves/{$mob->id}/undo")->assertSessionHas('status');
            $this->assertSame('planned', $mob->fresh()->status);
            $this->actingAs($p)->get("/moves/{$mob->id}/transporter")->assertForbidden();
        }

        $viewer = $this->person('view_only', ['service' => 'none', 'move' => 'view']);
        $this->actingAs($viewer)->get('/mob')->assertOk()->assertDontSee(route('moves.edit', $mob));
        $this->actingAs($viewer)->get("/moves/{$mob->id}/done")->assertForbidden();
        $this->actingAs($viewer)->put("/moves/{$mob->id}", ['done_at' => now()->format('Y-m-d\TH:i'), 'hourmeter' => '150'])->assertForbidden();
        $this->actingAs($this->person('view_only', ['service' => 'none', 'move' => 'none']))->get('/mob')->assertForbidden();
    }

    public function test_client_and_machine_stay_fixed_on_edit_and_client_page_lists_jobs(): void
    {
        $sales = $this->person('sales');
        $m = $this->machine('FX');
        $other = $this->machine('OT');
        $this->actingAs($sales)->post('/rental', $this->jobInput($m, ['site_map_url' => 'https://maps.app.goo.gl/abc123']));
        $job = RentalJob::latest('id')->first();
        $this->actingAs($sales)->get("/rental/{$job->id}/edit")->assertOk()->assertSee('See all jobs with this client')->assertDontSee('name="client_name"', false);

        $this->actingAs($sales)->put("/rental/{$job->id}", $this->jobInput($other, ['client_name' => 'SOMEONE ELSE', 'rate' => '3000']));
        $job->refresh();
        $this->assertSame($m->id, $job->machine_id, 'machine not changed by edit');
        $this->assertSame('ACME TEST SDN BHD', $job->client->name, 'client not changed by edit');
        $this->assertSame('3000.00', $job->rate);

        $this->actingAs($sales)->get("/rental/{$job->id}")->assertSee('https://maps.app.goo.gl/abc123')->assertSee(route('clients.show', $job->client_id));
        $this->actingAs($sales)->get("/clients/{$job->client_id}")->assertOk()->assertSee($m->unit_id)->assertSee($job->number());
        $this->actingAs($sales)->from('/rental/new')->post('/rental', $this->jobInput($m, ['site_map_url' => 'not a link']))->assertSessionHasErrors('site_map_url');
    }

    public function test_duplicate_job_copies_details_and_picks_another_machine(): void
    {
        $sales = $this->person('sales');
        $a = $this->machine('DA'); $a->update(['model' => 'DUP-'.uniqid()]);
        $b = $this->machine('DB'); $b->update(['model' => $a->model, 'pma_expiry' => today()->addDays(5)]);
        $this->actingAs($sales)->post('/rental', $this->jobInput($a, ['site_name' => 'Dup Site', 'rate' => '3100', 'site_pic_name' => 'Ali']));
        $src = RentalJob::latest('id')->first();

        $this->actingAs($sales)->get("/rental/{$src->id}")->assertSee('copy='.$src->id, false)->assertSee('Duplicate');
        // Step 1: availability with the source dates and model; the source machine is on rental then.
        $this->actingAs($sales)->get('/rental/new?copy='.$src->id)->assertOk()->assertSee('Duplicating')
            ->assertSee('<strong>'.$b->unit_id.'</strong>', false)->assertSee('Rental ready')->assertSee('copy='.$src->id, false);
        // Calendar shows the PMA expiry box and carries the copy into the booking.
        $this->actingAs($sales)->get('/rental/new?view=calendar&copy='.$src->id.'&start='.$src->start_date->toDateString().'&end='.$src->end_date->toDateString().'&model='.$a->model)
            ->assertOk()->assertSee('class="g-pma"', false)->assertSee('PMA expires')->assertSee('"copy":'.$src->id, false);
        // Step 2: form prefilled.
        $this->actingAs($sales)->get('/rental/new?copy='.$src->id.'&machine='.$b->id.'&start='.$src->start_date->toDateString().'&end='.$src->end_date->toDateString())
            ->assertOk()->assertSee('value="ACME TEST SDN BHD"', false)->assertSee('value="Dup Site"', false)->assertSee('value="3100.00"', false)
            ->assertSee('name="duplicate_of" value="'.$src->id.'"', false);
        $this->actingAs($sales)->post('/rental', $this->jobInput($b, ['site_name' => 'Dup Site', 'rate' => '3100', 'duplicate_of' => $src->id]))->assertSessionHasNoErrors();
        $copy = RentalJob::latest('id')->first();
        $this->assertNotEquals($src->id, $copy->id);
        $this->assertSame($src->client_id, $copy->client_id);
        $this->assertSame($b->id, $copy->machine_id);
        $this->assertTrue($copy->remarksLog()->where('body', 'like', 'Duplicated from '.$src->number().'%')->exists());
    }

    public function test_job_with_next_rental_within_14_days_is_flagged(): void
    {
        $sales = $this->person('sales');
        $m = $this->machine('NX');
        $this->actingAs($sales)->post('/rental', $this->jobInput($m, ['start_date' => today()->subDays(5)->toDateString(), 'end_date' => today()->addDays(6)->toDateString(), 'site_name' => 'NX Site']));
        $cur = RentalJob::latest('id')->first();
        $this->actingAs($sales)->post('/rental', $this->jobInput($m, ['start_date' => today()->addDays(10)->toDateString(), 'end_date' => today()->addDays(40)->toDateString(), 'site_name' => 'NX Site']));
        $next = RentalJob::latest('id')->first();

        $this->actingAs($sales)->get("/rental/{$cur->id}")->assertSee('Next rental lined up')->assertSee($next->number())->assertSee('in 10 days')
            ->assertSee("can't be extended past ".today()->addDays(9)->format('j M Y'), false);
        $this->actingAs($sales)->get("/rental/{$next->id}")->assertDontSee('Next rental lined up');
        $this->actingAs($sales)->get('/rental?q=NX+Site')->assertSee('Next job in 10d');
        // Further than 14 days out: no alert.
        $next->fresh()->update(['start_date' => today()->addDays(20)->toDateString()]);
        $this->actingAs($sales)->get("/rental/{$cur->id}")->assertDontSee('Next rental lined up');
    }

    public function test_machine_swap_after_breakdown(): void
    {
        $sales = $this->person('sales');
        $broken = $this->machine('BR');
        $spare = $this->machine('SP');
        $overdue = $this->machine('OD', now()->subMonths(5)->toDateString());
        DB::table('service_tasks')->insert(['machine_id' => $overdue->id, 'item' => 'Broken', 'done' => false]); // in the workshop: not offered
        $this->actingAs($sales)->post('/rental', $this->jobInput($broken, ['start_date' => today()->subDays(10)->toDateString(), 'end_date' => today()->addDays(20)->toDateString()]));
        $job = RentalJob::latest('id')->first();
        // Accounts already invoiced the current month.
        $line = BillingLine::where('job_id', $job->id)->firstOrFail();
        $line->update(['invoiced' => true, 'invoice_no' => 'TIV-SWAP', 'invoiced_amount' => 2800]);

        $this->actingAs($sales)->get("/rental/{$job->id}/swap")->assertOk()->assertSee('with start date is the day after the swap date')->assertSee('Acknowledge');
        $this->actingAs($sales)->get("/rental/{$job->id}/swap?ack=1")->assertOk()->assertSee($spare->unit_id)->assertDontSee($overdue->unit_id)->assertDontSee('<option value="'.$broken->id.'"', false);
        $this->actingAs($this->person('logistics'))->get("/rental/{$job->id}/swap")->assertForbidden();
        $this->actingAs($sales)->from("/rental/{$job->id}/swap?ack=1")->post("/rental/{$job->id}/swap", ['swap_date' => today()->toDateString(), 'machine_id' => $overdue->id])
            ->assertSessionHasErrors('machine_id');

        $this->actingAs($sales)->post("/rental/{$job->id}/swap", ['swap_date' => today()->toDateString(), 'machine_id' => $spare->id, 'reason' => 'hydraulic leak']);
        $new = RentalJob::where('replaced_job_id', $job->id)->firstOrFail();
        $job->refresh();
        $this->assertSame(today()->toDateString(), $job->end_date->toDateString());
        $this->assertSame($spare->id, $new->machine_id);
        $this->assertSame(today()->addDay()->toDateString(), $new->start_date->toDateString(), 'replacement billed from the day after the swap');
        $this->assertSame(today()->addDays(20)->toDateString(), $new->end_date->toDateString());
        $this->assertSame([$job->client_id, '2800.00', 'Site A'], [$new->client_id, $new->rate, $new->site_name]);
        $this->assertSame(today()->toDateString(), $job->movements()->where('kind', 'demob')->first()->planned_date->toDateString());
        $this->assertSame(today()->toDateString(), $new->movements()->where('kind', 'mob')->first()->planned_date->toDateString(), 'delivered on the swap day');
        $this->actingAs($sales)->from("/rental/{$new->id}/swap?ack=1")->post("/rental/{$new->id}/swap", ['swap_date' => $new->end_date->toDateString(), 'machine_id' => $broken->id])
            ->assertSessionHasErrors('swap_date');

        $line->refresh();
        $this->assertStringContainsString("Machine ID {$broken->unit_id} is swapped with machine ID {$spare->unit_id} due to breakdown", $line->flag_note);
        $acc = $this->person('accounts');
        $this->actingAs($acc)->get('/accounts')->assertSee('1 invoice to check');
        $this->actingAs($acc)->get('/accounts?flagged=1')->assertSee('TIV-SWAP')->assertSee('Machine swapped');
        $this->actingAs($acc)->get("/accounts/{$line->id}")->assertSee('Acknowledge');
        $this->actingAs($sales)->post("/accounts/{$line->id}/acknowledge")->assertForbidden();
        $this->actingAs($acc)->post("/accounts/{$line->id}/acknowledge");
        $this->assertNotNull($line->fresh()->flag_ack_at);
        $this->actingAs($acc)->get('/accounts')->assertDontSee('to check');

        // Next day: the replacement's first line is made and flagged too; accounts delete it to keep the old invoice.
        Billing::sync($new->fresh(['machine', 'client']), CarbonImmutable::today()->addDay());
        $newLine = BillingLine::where('job_id', $new->id)->whereNull('deleted_at')->firstOrFail();
        $this->assertStringContainsString('swapped', $newLine->flag_note);
        $this->actingAs($acc)->get('/accounts?flagged=1')->assertSee($spare->unit_id);
        $this->actingAs($acc)->delete("/accounts/{$newLine->id}")->assertRedirect();
        $this->assertNotNull($newLine->fresh()->deleted_at);
        Billing::sync($new->fresh(['machine', 'client']), CarbonImmutable::today()->addDays(2));
        $this->assertSame(0, BillingLine::where('job_id', $new->id)->whereNull('deleted_at')->count(), 'deleted line not made again');
        $this->actingAs($acc)->delete("/accounts/{$line->id}")->assertSessionHas('status'); // issued ones too (update-158)

        $this->actingAs($sales)->get("/rental/{$job->id}")->assertSee('The rental continues as')->assertSee($new->number());
        $this->actingAs($sales)->get("/rental/{$new->id}")->assertSee('Replacement machine');
    }

    /** update-96: the machine opens its page like the client does, and the PM notice says what the hours are. */
    public function test_job_page_links_the_machine_and_explains_run_hours(): void
    {
        $m = $this->machine('RH', now()->subMonths(5)->toDateString()); // PM at 90 h, now 100 h
        $sales = $this->person('sales', ['master' => 'view']);
        $this->actingAs($sales)->post('/rental', $this->jobInput($m, ['start_date' => today()->toDateString()]));
        $job = RentalJob::where('machine_id', $m->id)->firstOrFail();
        $this->get('/rental/'.$job->id)->assertOk()->assertSee(route('fleet.show', $m), false)
            ->assertSee('The machine has run 10 hours since that PM (hourmeter 90.0 to 100.0).')->assertSee('days ago)');
        $this->get(route('rental.edit', $job))->assertOk()->assertSee(route('fleet.show', $m), false);

        // Without fleet access: plain text, no dead link.
        $this->actingAs($this->person('sales', ['master' => 'none']))->get('/rental/'.$job->id)->assertOk()
            ->assertDontSee(route('fleet.show', $m), false)->assertSee($m->unit_id);
    }

    /** zul 29 Dec (update-146): RJ-03374 had the wrong machine; ended, moved and invoiced, and all of it goes to the right one. */
    public function test_wrong_machine_is_corrected_on_an_ended_and_invoiced_job(): void
    {
        $sales = $this->person('sales', ['accounts' => 'none']);
        [$wrong, $right, $busy] = [$this->machine('WR'), $this->machine('RT'), $this->machine('BU')];
        $depot = fn (string $n) => DB::table('depots')->insertGetId(['name' => $n.uniqid()]);
        [$home, $yard] = [$depot('Home'), $depot('Yard')];
        $name = fn (int $id) => DB::table('depots')->where('id', $id)->value('name');
        $wrong->update(['ownership' => 'own_fleet', 'depot_id' => $yard]);
        $right->update(['ownership' => 'own_fleet', 'depot_id' => $home]);
        $before = Movement::create(['machine_id' => $wrong->id, 'kind' => 'demob', 'status' => 'done', 'planned_date' => today()->subDays(60), 'done_at' => now()->subDays(60), 'hourmeter' => 100, 'to_location' => $name($home)]);
        $past = ['start_date' => today()->subDays(5)->toDateString(), 'end_date' => today()->subDays(3)->toDateString()];
        $this->actingAs($sales)->post('/rental', $this->jobInput($wrong, $past + ['rental_type' => 'daily', 'rate' => '350']));
        $job = RentalJob::latest('id')->first();
        $this->actingAs($sales)->post('/rental', $this->jobInput($busy, $past));
        $other = RentalJob::latest('id')->first();
        $job->movements()->where('kind', 'mob')->first()->update(['status' => 'done', 'done_at' => now()->subDays(5), 'hourmeter' => 500]);
        $job->movements()->where('kind', 'demob')->first()->update(['status' => 'done', 'done_at' => now()->subDays(2), 'hourmeter' => 510, 'to_location' => $name($yard)]);
        $wrong->syncHourmeter();
        $this->assertSame(510.0, (float) $wrong->fresh()->current_hourmeter);
        $line = BillingLine::where('job_id', $job->id)->firstOrFail();
        $line->update(['invoiced' => true, 'invoice_no' => 'TIV-WR', 'invoiced_amount' => 1050]);
        $charge = BackCharge::create(['job_id' => $job->id, 'machine_unit_id' => $wrong->unit_id, 'amount' => 5, 'issued' => false, 'created_at' => now()]);
        $call = DB::table('service_calls')->insertGetId(['job_id' => $job->id, 'machine_id' => $wrong->id, 'issue' => 'Leak', 'reported_at' => now()->subDays(4)]);
        $report = fn (Machine $m, ?int $j) => DB::table('inspection_reports')->insertGetId(['report_no' => 'PM-C-'.uniqid(), 'machine_id' => $m->id, 'machine_type' => 'scissor_lift', 'job_id' => $j, 'report_date' => now()->subDays(4)]);
        [$stays, $joins] = [$report($wrong, $job->id), $report($right, null)];

        $url = "/rental/{$job->id}/machine";
        $colleague = $this->person('sales');
        $colleague->update(['name' => 'Someone else']);
        $this->actingAs($colleague)->get($url)->assertForbidden();
        $this->actingAs($colleague)->post($url, ['machine_id' => $right->id])->assertForbidden();
        $this->actingAs($colleague)->get("/rental/{$job->id}")->assertDontSee('Wrong machine?');
        $this->actingAs($this->person('logistics'))->get($url)->assertForbidden();

        $this->actingAs($sales)->get("/rental/{$job->id}")->assertSee('Wrong machine?');
        $this->actingAs($sales)->get("/rental/{$job->id}/edit")->assertOk()->assertSee('Wrong machine picked?')->assertDontSee('The machine changes only by a swap');
        $this->actingAs($sales)->get($url)->assertOk()->assertSee($right->unit_id)->assertSee('(booked, '.$other->number().')')->assertDontSee('1 invoice');
        $this->actingAs($this->person('admin'))->get($url)->assertOk()->assertSee('1 invoice');
        foreach ([$busy->id, $wrong->id, 0, ''] as $bad) {
            $this->actingAs($sales)->from($url)->post($url, ['machine_id' => $bad])->assertSessionHasErrors('machine_id');
        }
        $this->assertSame($wrong->id, $job->fresh()->machine_id);

        $this->actingAs($sales)->post($url, ['machine_id' => $right->id, 'reason' => 'Told by the driver.'])->assertRedirect("/rental/{$job->id}");
        $job->refresh();
        $this->assertSame([$right->id, '350.00', $past['start_date'], $past['end_date']], [$job->machine_id, $job->rate, $job->start_date->toDateString(), $job->end_date->toDateString()]);
        $this->assertSame([$right->id, $right->id], $job->movements()->pluck('machine_id')->all());
        $this->assertSame($wrong->id, $before->fresh()->machine_id, 'other jobs untouched');
        $line->refresh();
        $this->assertSame([$right->unit_id, 'TIV-WR', '1050.00', null], [$line->machine_unit_id, $line->invoice_no, (string) $line->invoiced_amount, $line->flag_note]);
        $this->assertSame($right->unit_id, $charge->fresh()->machine_unit_id);
        $this->assertSame($right->id, (int) DB::table('service_calls')->where('id', $call)->value('machine_id'));
        $link = fn (int $id) => (array) DB::table('inspection_reports')->where('id', $id)->first(['machine_id', 'job_id']);
        $this->assertEquals(['machine_id' => $wrong->id, 'job_id' => null], $link($stays));
        $this->assertEquals(['machine_id' => $right->id, 'job_id' => $job->id], $link($joins));
        $this->assertSame([510.0, $yard], [(float) $right->fresh()->current_hourmeter, (int) $right->fresh()->depot_id]);
        $this->assertSame([100.0, $home], [(float) $wrong->fresh()->current_hourmeter, (int) $wrong->fresh()->depot_id]);
        $this->assertStringContainsString("Machine corrected from {$wrong->unit_id} to {$right->unit_id}", $job->remarksLog()->latest('id')->first()->body);
        $this->actingAs($sales)->get("/rental/{$job->id}")->assertOk()->assertSee($right->unit_id);

        // Billing's daily run makes nothing new.
        Billing::sync($job->fresh(['machine', 'client']));
        $this->assertSame(1, BillingLine::where('job_id', $job->id)->whereNull('deleted_at')->count());

        $job->update(['status' => 'cancelled']);
        $this->actingAs($sales)->get($url)->assertNotFound();
    }
}
