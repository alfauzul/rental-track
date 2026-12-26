<?php

namespace Tests\Feature;

use App\Models\BillingLine;
use App\Models\Client;
use App\Models\Machine;
use App\Models\MmhePaperwork;
use App\Models\RentalJob;
use App\Models\Staff;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/** zul 23 Dec (update-74): MMHE tick on a job, the MMHE page and its five steps, and the switch on Invoices. */
class MmheProcedureTest extends TestCase
{
    use DatabaseTransactions;

    private function person(string $role): Staff
    {
        return Staff::forceCreate(['name' => 'Mm '.$role, 'email' => 'mm'.uniqid().'@equip-inc.com', 'role' => $role, 'active' => true, 'must_change_password' => false]);
    }

    private function job(array $x = []): RentalJob
    {
        $m = Machine::forceCreate(['unit_id' => 'MM'.uniqid(), 'machine_type' => 'boom_lift', 'ownership' => 'own_fleet']);
        $c = Client::forceCreate(['name' => 'Client '.uniqid()]);

        return RentalJob::forceCreate($x + ['machine_id' => $m->id, 'client_id' => $c->id, 'status' => 'confirmed', 'rental_type' => 'monthly', 'rate' => 3000,
            'start_date' => today()->subDays(20), 'end_date' => today()->subDays(5), 'mmhe' => true, 'mmhe_project' => 'LNG TEST']);
    }

    private function line(RentalJob $j, array $x = []): BillingLine
    {
        return BillingLine::forceCreate($x + ['job_id' => $j->id, 'machine_unit_id' => $j->machine->unit_id, 'client_name' => $j->client->name, 'manual' => true,
            'due_date' => $j->start_date, 'amount_to_invoice' => 3000, 'rental_type' => 'monthly', 'rate' => 3000]);
    }

    public function test_job_form_tick_needs_a_project_and_tags_the_list(): void
    {
        $sales = $this->person('sales');
        $m = Machine::forceCreate(['unit_id' => 'MF'.uniqid(), 'machine_type' => 'boom_lift', 'ownership' => 'own_fleet']);
        $form = ['client_name' => 'Yard '.uniqid(), 'machine_id' => $m->id, 'status' => 'confirmed', 'start_date' => today()->toDateString(),
            'end_date' => today()->addDays(9)->toDateString(), 'rental_type' => 'monthly', 'rate' => 7500];

        $this->actingAs($sales)->get('/rental/new?skip=1')->assertOk()->assertSee('MMHE Procedure')->assertSee('MMHE Project Name');
        $this->post('/rental', $form + ['mmhe' => '1', 'mmhe_project' => ''])->assertSessionHasErrors('mmhe_project');
        $this->post('/rental', $form + ['mmhe' => '1', 'mmhe_project' => 'LNG ALPHA'])->assertSessionHasNoErrors();
        $j = RentalJob::where('machine_id', $m->id)->firstOrFail();
        $this->assertTrue($j->mmhe);
        $this->get('/rental?q='.$m->unit_id)->assertSee('– LNG ALPHA')->assertSee('<span class="chip teal">MMHE</span>', false);
        $this->get('/rental?q=LNG+ALPHA')->assertSee($m->unit_id);
        $this->get("/rental/{$j->id}")->assertSee('0 of 5 steps done');
        $this->get("/rental/{$j->id}/edit")->assertSee('value="LNG ALPHA"', false);
        $this->get('/rental/new?skip=1&copy='.$j->id)->assertSee('value="LNG ALPHA"', false);

        // Unticking takes the tag off but keeps the name for next time.
        $this->put("/rental/{$j->id}", $form + ['mmhe' => '0', 'mmhe_project' => 'LNG ALPHA'])->assertSessionHasNoErrors();
        $this->assertFalse($j->refresh()->mmhe);
        $this->assertSame('LNG ALPHA', $j->mmhe_project);
        $this->get('/rental?q='.$m->unit_id)->assertDontSee('LNG ALPHA</span>', false);
        $this->get("/mmhe/{$j->id}")->assertNotFound();
    }

    public function test_page_lists_jobs_and_keeps_ended_jobs_until_done_and_invoiced(): void
    {
        $p = 'PROJ '.uniqid();
        $a = $this->job(['mmhe_project' => $p]);
        $b = $this->job(['mmhe_project' => strtolower($p)]);
        $gone = $this->job(['mmhe_project' => $p, 'status' => 'cancelled']);
        $done = array_fill_keys(array_keys(MmhePaperwork::STEPS), true);
        MmhePaperwork::create($done + ['job_id' => $b->id]);
        $this->line($b);

        $this->actingAs($this->person('accounts'))->get('/mmhe?q='.urlencode($p))->assertOk()
            ->assertSee($a->machine->unit_id)->assertSee($b->machine->unit_id)->assertSee('bar waiting')->assertSee('5 of 5 steps')->assertSee('0 of 5 steps')->assertDontSee($gone->machine->unit_id);
        $this->get('/mmhe?sort=steps&dir=desc&q='.urlencode($p))->assertSeeInOrder([$b->machine->unit_id, $a->machine->unit_id]);
        $this->get('/mmhe?sort=steps&dir=asc&q='.urlencode($p))->assertSeeInOrder([$a->machine->unit_id, $b->machine->unit_id]);

        // Every line of the job, the ones the billing rules added included.
        BillingLine::where('job_id', $b->id)->update(['invoiced' => true, 'invoice_no' => 'X1', 'invoice_date' => today(), 'invoiced_amount' => 3000]);
        $this->get('/mmhe?q='.urlencode($p))->assertDontSee($b->machine->unit_id);
        $this->get('/mmhe?tab=completed&q='.urlencode($p))->assertSee($b->machine->unit_id)->assertDontSee($a->machine->unit_id);
        $this->get('/services')->assertSee(route('mmhe'), false);
        // Service can look (rental view) but not change the steps.
        $this->actingAs($this->person('service'))->get("/mmhe/{$a->id}")->assertOk()->assertDontSee('type="submit">Save', false);
    }

    public function test_steps_go_in_order_and_open_the_invoice_button(): void
    {
        $j = $this->job();
        $this->line($j);
        $url = "/mmhe/{$j->id}";
        $this->actingAs($this->person('accounts'))->get($url)->assertOk()
            ->assertSeeInOrder(['SO Issuance', 'Issue Note', 'SOC + WDR Submission', 'SOC + WDR Approval', 'CPC Submission'])->assertDontSee('To issue invoice');

        $this->put($url, ['issue_note' => '1', 'issue_note_no' => '55'])->assertSessionHasErrors('issue_note');
        $this->assertSame(0, MmhePaperwork::where('job_id', $j->id)->count());

        $this->put($url, ['so_issued' => '1', 'so_no' => '1S0001'])->assertSessionHasNoErrors()->assertSessionHas('status', 'Steps saved. Next: Issue Note.');
        $this->put($url, ['so_issued' => '1', 'so_no' => 'OLD PAGE'])->assertSessionHas('error');
        $steps = MmhePaperwork::where('job_id', $j->id)->firstOrFail();
        $this->assertSame('1S0001', $steps->so_no);

        $seen = fn () => ['seen' => $steps->refresh()->updated_at->format('Y-m-d H:i:s')];
        $all = ['so_issued' => '1', 'so_no' => '1S0001', 'issue_note' => '1', 'issue_note_no' => '55', 'soc_wdr_submitted' => '1', 'soc_wdr_no' => '#9',
            'soc_wdr_approved' => '1', 'cpc_submitted' => '1', 'cpc_id' => 'CPC-7'];
        $this->put($url, $all + $seen())->assertSessionHasNoErrors();
        $this->assertSame('CPC-7', $steps->refresh()->cpc_id);
        $this->get($url)->assertSee('To issue invoice')->assertSee('jobs=mmhe&amp;job='.$j->id, false);

        // Unticking keeps the number.
        $this->put($url, array_diff_key($all, ['cpc_submitted' => 1]) + $seen())->assertSessionHasNoErrors();
        $this->assertFalse($steps->refresh()->cpc_submitted);
        $this->assertSame('CPC-7', $steps->cpc_id);
        $this->get($url)->assertDontSee('To issue invoice');

        $this->actingAs($this->person('service'))->put($url, $all)->assertForbidden();
    }

    /** zul 23 Dec (update-75): no invoice before the steps are done; the full bar is orange until it is issued. */
    public function test_invoice_waits_for_the_steps_and_bar_turns_green_once_issued(): void
    {
        $j = $this->job(['start_date' => today()->addDays(3), 'end_date' => today()->addDays(9)]); // Upcoming: only the line made here.
        $l = $this->line($j);
        $post = ['invoiced' => '1', 'invoice_no' => 'INV-9', 'invoice_date' => today()->toDateString(), 'invoiced_amount' => '3000'];
        $msg = 'Invoice cannot be issued until all steps for CPC claim have been completed.';
        $this->actingAs($this->person('accounts'))->get("/accounts/{$l->id}")->assertOk()->assertSee($msg)->assertSee(route('mmhe.show', $j), false);
        $this->get("/accounts/{$l->id}/edit")->assertRedirect("/accounts/{$l->id}")->assertSessionHas('mmhe_blocked');
        $this->post("/accounts/{$l->id}/invoice", $post)->assertSessionHas('mmhe_blocked');
        $this->assertFalse((bool) $l->refresh()->invoiced);

        MmhePaperwork::create(array_fill_keys(array_keys(MmhePaperwork::STEPS), true) + ['job_id' => $j->id]);
        $this->get("/mmhe/{$j->id}")->assertSee('bar waiting')->assertSee('To issue invoice');
        $this->get("/accounts/{$l->id}")->assertDontSee($msg);
        $this->get("/accounts/{$l->id}/edit")->assertOk();
        $this->post("/accounts/{$l->id}/invoice", $post)->assertSessionHasNoErrors();
        $this->assertTrue((bool) $l->refresh()->invoiced);
        $this->get("/mmhe/{$j->id}")->assertSee('bar full')->assertDontSee('To issue invoice')->assertSee('View invoice');

        // An invoice already issued stays editable even if a step is unticked later, and other jobs are not affected.
        MmhePaperwork::where('job_id', $j->id)->update(['cpc_submitted' => false]);
        $this->get("/accounts/{$l->id}/edit")->assertOk();
        $this->get('/accounts/'.$this->line($this->job(['mmhe' => false]))->id)->assertDontSee($msg);
    }

    public function test_invoices_switch_and_single_job_view(): void
    {
        $mm = $this->job();
        $other = $this->job(['mmhe' => false]);
        $this->line($mm);
        $this->line($other);
        $old = 'ORPHAN'.uniqid();
        BillingLine::forceCreate(['machine_unit_id' => $old, 'client_name' => 'Old', 'due_date' => today()->subYears(30), 'amount_to_invoice' => 10]);
        [$u, $v] = [$mm->machine->unit_id, $other->machine->unit_id];
        $this->actingAs($this->person('accounts'));

        // Opens on Non-MMHE; All is the last tab (zul 27 Dec).
        $this->get('/accounts?per=100')->assertDontSee($u)->assertSee($v)->assertSeeInOrder(['>Non-MMHE</a>', '>MMHE</a>', '>All</a>'], false);
        $this->get('/accounts?jobs=all&per=100')->assertSee($u)->assertSee($v);
        $this->get("/accounts?job={$mm->id}")->assertSee($u);
        // An MMHE invoice to check still shows in the banner on the Non-MMHE tab, and its link lists it.
        BillingLine::query()->whereNotNull('flag_note')->update(['flag_ack_at' => now()]);
        BillingLine::where('job_id', $mm->id)->limit(1)->update(['flag_note' => 'Machine swapped', 'flag_at' => now(), 'flag_ack_at' => null]);
        $this->get('/accounts')->assertSee('1 invoice to check')->assertSee('flagged=1&amp;jobs=all', false);
        $this->get('/accounts?flagged=1')->assertSee($u);
        $this->get('/accounts?jobs=mmhe&per=100')->assertSee($u)->assertDontSee($v)->assertDontSee($old);
        $this->get('/accounts?jobs=non_mmhe&per=100')->assertDontSee($u)->assertSee($v)->assertSee($old);
        $this->get("/accounts?jobs=mmhe&job={$mm->id}")->assertSee('Showing only the invoices of')->assertSee($u)->assertSee('picked');

        // Everything of the job issued: the link shows its issued invoices instead of an empty list.
        BillingLine::where('job_id', $mm->id)->update(['invoiced' => true, 'invoice_no' => 'INV-MM', 'invoice_date' => today(), 'invoiced_amount' => 3000]);
        $this->get("/accounts?jobs=mmhe&job={$mm->id}")->assertSee('INV-MM');
    }
}
