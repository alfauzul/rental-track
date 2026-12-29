<?php

namespace Tests\Feature;

use App\Billing\Billing;
use App\Models\BackCharge;
use App\Models\BillingLine;
use App\Models\Client;
use App\Models\InspectionReport;
use App\Models\Machine;
use App\Models\Movement;
use App\Models\Payment;
use App\Models\RentalJob;
use App\Models\ServiceCall;
use App\Models\ServiceTask;
use App\Models\Staff;
use App\Support\Readiness;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** An admin deletes a rental job with the records they tick, and restores it (update-149). */
class DeleteRentalJobTest extends TestCase
{
    use DatabaseTransactions;

    private Machine $m;

    private function person(string $role, array $levels = []): Staff
    {
        $s = Staff::forceCreate(['name' => 'T '.$role.uniqid(), 'email' => $role.uniqid().'@equip-inc.com', 'role' => $role, 'active' => true, 'must_change_password' => false]);
        foreach ($levels as $m => $l) {
            DB::table('staff_access')->insert(['staff_id' => $s->id, 'module' => $m, 'level' => $l]);
        }

        return $s;
    }

    private function job(int $from, int $to, array $more = []): RentalJob
    {
        return RentalJob::forceCreate($more + ['client_id' => Client::forceCreate(['name' => 'C '.uniqid()])->id, 'machine_id' => $this->m->id, 'status' => 'confirmed',
            'start_date' => today()->addDays($from), 'end_date' => today()->addDays($to), 'rental_type' => 'weekly', 'rate' => 700, 'site_name' => 'Site']);
    }

    private function move(RentalJob $j, string $kind, int $day, float $hours, ?string $to = null): Movement
    {
        return Movement::create(['job_id' => $j->id, 'machine_id' => $j->machine_id, 'kind' => $kind, 'status' => 'done', 'planned_date' => today()->addDays($day),
            'done_at' => today()->addDays($day)->setTime(9, 0), 'hourmeter' => $hours, 'to_location' => $to]);
    }

    private function report(string $kind, int $day, ?RentalJob $j, array $more = []): InspectionReport
    {
        return InspectionReport::forceCreate($more + ['report_no' => strtoupper(substr($kind, 0, 2)).uniqid(), 'kind' => $kind, 'status' => 'completed', 'machine_id' => $this->m->id, 'machine_type' => 'scissor_lift', 'job_id' => $j?->id,
            'inspection_type' => $kind === 'pm' ? 'First Quarterly / Every 250 Hours' : 'Daily / Every 8 Hours', 'report_date' => today()->addDays($day)->setTime(12, 0)]);
    }

    /** An earlier rental, then a job that has run, with every kind of record. */
    private function full(): array
    {
        $a = DB::table('depots')->insertGetId(['name' => 'Depot A'.uniqid()]);
        $b = DB::table('depots')->insertGetId(['name' => 'Depot B'.uniqid()]);
        $name = fn ($id) => DB::table('depots')->where('id', $id)->value('name');
        $this->m = Machine::forceCreate(['unit_id' => 'DJ-'.uniqid(), 'model' => 'GS-1930', 'machine_type' => 'scissor_lift', 'ownership' => 'own_fleet', 'in_fleet' => true, 'hidden' => false, 'depot_id' => $b, 'current_hourmeter' => 150]);
        $old = $this->job(-90, -60);
        $this->move($old, 'mob', -90, 80);
        $this->move($old, 'demob', -60, 100, $name($a));
        $j = $this->job(-30, -10);
        $this->move($j, 'mob', -30, 110);
        $this->move($j, 'demob', -10, 150, $name($b));
        $line = fn (array $x) => BillingLine::create($x + ['job_id' => $j->id, 'client_name' => 'C', 'machine_unit_id' => $this->m->unit_id, 'due_date' => today()->subDays(30), 'period_start' => today()->subDays(30), 'period_end' => today()->subDays(24), 'amount_to_invoice' => 700]);
        $paid = $line(['invoiced' => true, 'invoice_no' => 'INV-PAID', 'invoice_date' => today()->subDays(30), 'invoiced_amount' => 700, 'payment_received' => true]);
        $withCn = $line(['invoiced' => true, 'invoice_no' => 'INV-CN', 'invoice_date' => today()->subDays(20), 'invoiced_amount' => 700, 'cn_issued' => true, 'cn_no' => 'CN-1', 'cn_date' => today(), 'cn_amount' => 200, 'cn_remarks' => 'Early', 'period_start' => today()->subDays(23), 'period_end' => today()->subDays(17)]);

        return ['old' => $old, 'job' => $j, 'a' => $a, 'b' => $b, 'paid' => $paid, 'withCn' => $withCn,
            'pay' => Payment::create(['line_id' => $paid->id, 'payment_date' => today(), 'amount' => 700, 'created_by' => 'x', 'created_at' => now()]),
            'credit' => $line(['credit_for_id' => $withCn->id, 'amount_to_invoice' => -200, 'cn_issued' => true, 'cn_no' => 'CN-1', 'cn_date' => today(), 'cn_amount' => 200]),
            'open' => $line(['period_start' => today()->subDays(16), 'period_end' => today()->subDays(10)]),
            'charge' => BackCharge::create(['job_id' => $j->id, 'client_name' => 'C', 'machine_unit_id' => $this->m->unit_id, 'amount' => 50, 'issued' => true, 'invoice_no' => 'BC-1', 'created_at' => now()]),
            'pdi' => $this->report('pdi', -31, null, ['hourmeter' => 105]), 'pm' => $pm = $this->report('pm', -20, $j), 'pmPdi' => $this->report('pdi', -20, $j, ['combined_pm_id' => $pm->id]), 'ri' => $this->report('receiving', -9, null),
            'farPdi' => $this->report('pdi', -2, null), 'oldPdi' => $this->report('pdi', -91, null),
            'call' => ServiceCall::create(['job_id' => $j->id, 'machine_id' => $this->m->id, 'reported_at' => now()->subDays(15), 'issue' => 'Leak', 'closed' => true]),
            'task' => ServiceTask::create(['job_id' => $j->id, 'machine_id' => $this->m->id, 'item' => 'Paint', 'done' => true, 'added_at' => now()])];
    }

    private function gone($model): bool
    {
        return $model->fresh()->deleted_at !== null;
    }

    public function test_page_lists_the_trail(): void
    {
        $r = $this->full();
        $admin = $this->person('admin');
        $this->actingAs($admin)->get("/rental/{$r['job']->id}/edit")->assertOk()->assertSee("rental/{$r['job']->id}/delete");
        $page = $this->get("/rental/{$r['job']->id}/delete")->assertOk()
            ->assertSee('INV-PAID')->assertSee('RM 700.00')->assertSee('Credit note CN-1')->assertSee('Backcharge BC-1')->assertSee('Always deleted with the job')
            ->assertSee($r['pm']->report_no)->assertSee('PDI '.$r['pmPdi']->report_no.', made from this PM')->assertSee('This is the last PM')
            ->assertSee($r['pdi']->report_no)->assertSee('before the MOB')->assertSee($r['ri']->report_no)->assertSee('after the DEMOB')
            ->assertDontSee($r['farPdi']->report_no)->assertDontSee($r['oldPdi']->report_no)
            ->assertSee($r['call']->number())->assertSee('Workshop task')->getContent();
        $this->assertSame(1, substr_count($page, '<strong>Credit note CN-1'), 'the CN is on the invoice and on its credit line, listed once');
        $this->assertStringNotContainsString('value="report:'.$r['pmPdi']->id.'"', $page);
    }

    public function test_nothing_ticked_keeps_the_records_and_marks_them(): void
    {
        $r = $this->full();
        $j = $r['job'];
        $this->actingAs($this->person('admin'))->delete("/rental/{$j->id}")->assertRedirect(route('rental', ['tab' => 'deleted']))->assertSessionHas('status');
        $this->assertTrue($this->gone($j));
        $this->assertTrue($this->gone($r['open']), 'not issued: nothing left to bill');
        foreach (['paid', 'pay', 'withCn', 'credit', 'charge', 'pdi', 'pm', 'pmPdi', 'ri', 'call', 'task'] as $k) {
            $this->assertFalse($this->gone($r[$k]), $k);
        }
        $this->assertSame(0, Movement::live()->where('job_id', $j->id)->count());
        $this->assertSame(2, Movement::live()->where('job_id', $r['old']->id)->count());
        $m = $this->m->fresh();
        $this->assertSame($r['a'], (int) $m->depot_id, 'back in the depot of the DEMOB before');
        $this->assertEquals(105.0, $m->current_hourmeter);

        Billing::syncAll();
        $this->assertSame(3, BillingLine::where('job_id', $j->id)->whereNull('deleted_at')->count(), 'nothing is billed again');

        $no = 'RJ-'.str_pad($j->id, 5, '0', STR_PAD_LEFT).' (deleted)';
        foreach (["/accounts/{$r['paid']->id}", '/accounts?jobs=all&tab=all&q='.$m->unit_id, "/back-charges/{$r['charge']->id}", "/service/calls/{$r['call']->id}", "/service/tasks/{$r['task']->id}", "/service/reports/{$r['pm']->id}"] as $url) {
            $this->get($url)->assertOk()->assertSee($no);
        }
        $this->get('/accounts?flagged=1&jobs=all&q='.$m->unit_id)->assertSee('Rental job deleted');
        $this->get("/rental/{$j->id}")->assertOk()->assertSee('This job was deleted on')->assertSee('Still in the app')->assertSee('INV-PAID')->assertSee('Restore');
        $this->get('/rental?tab=deleted')->assertOk()->assertSee($no)->assertSee(str_replace(' ', "\u{A0}", 'Deleted '.RentalJob::day(today())));
        $this->get("/rental/{$j->id}/edit")->assertNotFound();
        $this->get("/rental/{$j->id}/delete")->assertNotFound();
        $this->delete("/rental/{$j->id}")->assertNotFound();
    }

    public function test_everything_ticked_goes_and_restore_brings_back_exactly_that(): void
    {
        $r = $this->full();
        $j = $r['job'];
        $earlier = BackCharge::create(['job_id' => $j->id, 'amount' => 1, 'created_at' => now(), 'deleted_at' => now()->subDay()]);
        $keys = ["invoice:{$r['paid']->id}", "invoice:{$r['withCn']->id}", "charge:{$r['charge']->id}", "report:{$r['pm']->id}", "report:{$r['pdi']->id}", "report:{$r['ri']->id}", "call:{$r['call']->id}", "task:{$r['task']->id}",
            "report:{$r['farPdi']->id}", 'invoice:999999999', 'nonsense']; // not on the list: ignored
        $this->actingAs($this->person('admin'))->delete("/rental/{$j->id}", ['records' => $keys])->assertSessionHasNoErrors()->assertSessionHas('status');
        $all = ['open', 'paid', 'pay', 'withCn', 'credit', 'charge', 'pdi', 'pm', 'pmPdi', 'ri', 'call', 'task'];
        foreach ($all as $k) {
            $this->assertTrue($this->gone($r[$k]), $k);
        }
        $this->assertFalse($this->gone($r['farPdi']));
        $this->assertSame('ri', Readiness::of($this->m->id)?->stage, 'judged by the rental before');
        $this->get('/payments?q='.$this->m->unit_id)->assertOk()->assertDontSee('INV-PAID');
        $this->get("/rental/{$j->id}")->assertSee('Deleted with it')->assertSee('Invoice INV-PAID')->assertDontSee('Still in the app');

        $this->post("/rental/{$j->id}/restore")->assertRedirect(route('rental.show', $j));
        foreach (['job', ...$all] as $k) {
            $this->assertFalse($this->gone($r[$k]), $k);
        }
        $this->assertTrue($this->gone($earlier));
        $this->assertNull($j->fresh()->deleted_with);
        $this->assertSame(2, Movement::live()->where('job_id', $j->id)->count());
        $this->assertSame(4, BillingLine::where('job_id', $j->id)->whereNull('deleted_at')->count(), 'no second entry');
        $this->assertSame($r['b'], (int) $this->m->fresh()->depot_id);
        $this->assertEquals(150.0, $this->m->fresh()->current_hourmeter);
        $this->assertTrue($r['paid']->fresh()->payment_received);
        $this->get("/rental/{$j->id}")->assertOk()->assertSee('Edit job')->assertSee('Job restored.');
    }

    public function test_credit_note_alone_comes_off_its_invoice_and_back(): void
    {
        $r = $this->full();
        $this->actingAs($this->person('admin'))->delete("/rental/{$r['job']->id}", ['records' => ["cn:{$r['credit']->id}"]])->assertSessionHas('status');
        $inv = $r['withCn']->fresh();
        $this->assertNull($inv->deleted_at);
        $this->assertFalse($inv->cn_issued);
        $this->assertNull($inv->cn_no);
        $this->assertTrue($this->gone($r['credit']));
        $this->post("/rental/{$r['job']->id}/restore")->assertSessionHasNoErrors();
        $inv = $inv->fresh();
        $this->assertSame(['CN-1', 'Early', 200.0, true, null], [$inv->cn_no, $inv->cn_remarks, (float) $inv->cn_amount, $inv->cn_issued, $inv->flag_note]);
        $this->assertFalse($this->gone($r['credit']));
    }

    public function test_credit_note_entered_on_the_invoice_can_be_ticked_too(): void
    {
        $r = $this->full();
        $r['credit']->delete();
        $this->actingAs($this->person('admin'))->get("/rental/{$r['job']->id}/delete")->assertSee('cn:'.$r['withCn']->id);
        $this->delete("/rental/{$r['job']->id}", ['records' => ["cn:{$r['withCn']->id}"]]);
        $this->assertSame([null, null], [$r['withCn']->fresh()->cn_no, $r['withCn']->fresh()->deleted_at]);
    }

    public function test_who_may_delete_and_what(): void
    {
        $r = $this->full();
        $j = $r['job'];
        $sales = $this->person('sales');
        $j->update(['sales_pic' => $sales->name]);
        $this->actingAs($sales)->get("/rental/{$j->id}/delete")->assertForbidden();
        $this->delete("/rental/{$j->id}")->assertSessionHas('error');
        $this->assertFalse($this->gone($j));

        // The sales PIC keeps the button for a job not started yet; ticks sent along do nothing.
        $new = $this->job(5, 9, ['sales_pic' => $sales->name]);
        $charge = BackCharge::create(['job_id' => $new->id, 'amount' => 1, 'created_at' => now()]);
        $this->get("/rental/{$new->id}/edit")->assertSee('Delete job')->assertDontSee("rental/{$new->id}/delete");
        $this->delete("/rental/{$new->id}", ['records' => ["charge:{$charge->id}"]])->assertSessionHas('status');
        $this->assertTrue($this->gone($new));
        $this->assertFalse($this->gone($charge));
        $this->get('/rental?tab=deleted')->assertDontSee('>Deleted', false);
        $this->get("/rental/{$new->id}")->assertOk()->assertDontSee('Restore');
        $this->post("/rental/{$new->id}/restore")->assertForbidden();

        // An admin without Accounts access does not see or delete accounts records.
        $this->actingAs($this->person('admin', ['accounts' => 'none']))->get("/rental/{$j->id}/delete")->assertOk()->assertDontSee('INV-PAID')->assertDontSee('RM 7')->assertSee('in Accounts will stay');
        $this->delete("/rental/{$j->id}", ['records' => ["invoice:{$r['paid']->id}"]])->assertSessionHas('status');
        $this->assertFalse($this->gone($r['paid']));
        $this->assertTrue($this->gone($r['open']));
    }

    public function test_restore_is_refused_when_the_machine_has_another_job_then(): void
    {
        $r = $this->full();
        $run = $this->job(-3, 10);
        $this->move($run, 'mob', -3, 160);
        $this->actingAs($this->person('admin'))->get("/rental/{$run->id}/delete")->assertSee('counts as On rental');
        $this->delete("/rental/{$run->id}");
        $this->assertFalse(RentalJob::onRentNow()->where('machine_id', $this->m->id)->exists());
        $other = $this->job(0, 5);
        $this->from("/rental/{$run->id}")->post("/rental/{$run->id}/restore")->assertRedirect("/rental/{$run->id}")->assertSessionHas('error');
        $this->assertTrue($this->gone($run));
        $this->assertSame(0, Movement::live()->where('job_id', $run->id)->count());
        $this->get("/rental/{$run->id}")->assertSee($other->number());
        $other->update(['status' => 'cancelled']);
        $this->post("/rental/{$run->id}/restore")->assertSessionHasNoErrors();
        $this->assertFalse($this->gone($run));
    }

    public function test_accounts_are_told(): void
    {
        $r = $this->full();
        $acc = $this->person('accounts');
        $this->actingAs($this->person('admin'))->delete("/rental/{$r['job']->id}", ['records' => ["invoice:{$r['paid']->id}"]]);
        $n = DB::table('user_notifications')->where('staff_id', $acc->id)->where('type', 'accounts_deleted')->get();
        $this->assertCount(1, $n);
        $this->assertStringStartsWith('2 accounts records for '.$this->m->unit_id.' deleted with rental job ', $n[0]->title);
        $this->assertStringContainsString('Invoice INV-PAID', $n[0]->body);
    }
}
