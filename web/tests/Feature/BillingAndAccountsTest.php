<?php

namespace Tests\Feature;

use App\Billing\Billing;
use App\Billing\DailySummary;
use App\Billing\MonthlyReport;
use App\Billing\MonthlySummary;
use App\Mail\InvoiceSummary;
use App\Mail\MonthlyInvoiceSummary;
use App\Models\BillingLine;
use App\Models\InvoiceLine;
use App\Models\Machine;
use App\Models\Payment;
use App\Models\RentalJob;
use App\Models\Staff;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class BillingAndAccountsTest extends TestCase
{
    use DatabaseTransactions;

    private function person(string $role): Staff
    {
        return Staff::forceCreate(['name' => 'T '.$role, 'email' => $role.uniqid().'@equip-inc.com', 'role' => $role, 'active' => true, 'must_change_password' => false]);
    }

    private function job(array $attrs): RentalJob
    {
        $m = Machine::forceCreate(['unit_id' => 'BT'.uniqid(), 'model' => 'GS-1930', 'machine_type' => 'scissor_lift', 'in_fleet' => true]);

        return RentalJob::forceCreate($attrs + ['machine_id' => $m->id, 'status' => 'confirmed', 'rental_type' => 'monthly', 'rate' => 3000]);
    }

    private function amounts(string $type, float $rate, string $start, string $end): array
    {
        $j = new RentalJob(['rental_type' => $type, 'rate' => $rate, 'start_date' => $start, 'end_date' => $end]);

        return array_map(fn ($p) => [$p['start']->toDateString(), $p['end']->toDateString(), $p['amount']], Billing::periods($j));
    }

    public function test_billing_rules_with_the_old_bugs_fixed(): void
    {
        // Weekly 16-22 Dec is a full week: RM550, not RM471.43 as the old script gave.
        $this->assertSame([['2026-12-16', '2026-12-22', 550.0]], $this->amounts('weekly', 550, '2026-12-16', '2026-12-22'));
        // Last short week: 2 days = 550 x 2 / 7.
        $this->assertSame([['2026-12-16', '2026-12-22', 550.0], ['2026-12-23', '2026-12-24', 157.14]], $this->amounts('weekly', 550, '2026-12-16', '2026-12-24'));
        // Monthly on the start date each month; a full month is the full rate, the rest is days / 30.
        $this->assertSame([
            ['2026-11-18', '2026-12-17', 1550.0], ['2026-12-18', '2027-01-17', 1550.0], ['2027-01-18', '2027-01-27', 516.67],
        ], $this->amounts('monthly', 1550, '2026-11-18', '2027-01-27'));
        // 31 Jan start: February bills on the 28th, then back to the 31st.
        $this->assertSame(['2026-01-31', '2026-02-28', '2026-03-31'], array_column($this->amounts('monthly', 1000, '2026-01-31', '2026-04-29'), 0));
        // Daily: one line for the whole rental.
        $this->assertSame([['2026-12-16', '2026-12-18', 1650.0]], $this->amounts('daily', 550, '2026-12-16', '2026-12-18'));
    }

    public function test_lines_are_made_in_advance_and_follow_job_changes_until_invoiced(): void
    {
        $job = $this->job(['start_date' => '2027-03-01', 'end_date' => '2027-05-15']);
        $this->assertSame(0, Billing::sync($job, CarbonImmutable::parse('2027-02-28')), 'nothing before the period starts');
        $this->assertSame(1, Billing::sync($job, CarbonImmutable::parse('2027-03-01')));
        $this->assertSame(0, Billing::sync($job, CarbonImmutable::parse('2027-03-01')), 'running twice adds nothing');
        $this->assertSame(1, Billing::sync($job, CarbonImmutable::parse('2027-04-02')));
        Billing::sync($job, CarbonImmutable::parse('2027-05-01'));
        $lines = BillingLine::where('job_id', $job->id)->whereNull('deleted_at')->orderBy('period_start')->get();
        $this->assertSame(['3000.00', '3000.00', '1500.00'], $lines->pluck('amount_to_invoice')->all()); // 1-15 May = 15/30

        // First line invoiced; then the job is cut short to 10 Apr.
        $lines[0]->update(['invoiced' => true, 'invoice_no' => 'TIV-1', 'invoiced_amount' => 3000]);
        $job->update(['end_date' => '2027-04-10']);
        Billing::sync($job->fresh(), CarbonImmutable::parse('2027-05-02'));
        $live = BillingLine::where('job_id', $job->id)->whereNull('deleted_at')->orderBy('period_start')->get();
        $this->assertSame(['3000.00', '1000.00'], $live->pluck('amount_to_invoice')->all(), 'April line now 10 days, May line removed');
        $this->assertSame('TIV-1', $live[0]->invoice_no, 'invoiced line untouched');

        $job->update(['status' => 'cancelled']);
        Billing::sync($job->fresh(), CarbonImmutable::parse('2027-05-02'));
        $this->assertSame(['TIV-1'], BillingLine::where('job_id', $job->id)->whereNull('deleted_at')->pluck('invoice_no')->all());
    }

    public function test_daily_job_extended_after_invoicing_bills_the_extra_days(): void
    {
        $job = $this->job(['rental_type' => 'daily', 'rate' => 500, 'start_date' => '2027-03-01', 'end_date' => '2027-03-03']);
        Billing::sync($job, CarbonImmutable::parse('2027-03-01'));
        BillingLine::where('job_id', $job->id)->update(['invoiced' => true, 'invoice_no' => 'TIV-2', 'invoiced_amount' => 1500]);
        $job->update(['end_date' => '2027-03-05']);
        Billing::sync($job->fresh(), CarbonImmutable::parse('2027-03-04'));
        $lines = BillingLine::where('job_id', $job->id)->whereNull('deleted_at')->orderBy('period_start')->get();
        $this->assertSame([['2027-03-01', '1500.00'], ['2027-03-04', '1000.00']], $lines->map(fn ($l) => [$l->period_start->toDateString(), $l->amount_to_invoice])->all());
    }

    public function test_imported_jobs_are_billed_only_after_glide_and_the_switch_over_day(): void
    {
        config(['billing.start_date' => '2027-03-10']);
        $job = $this->job(['rental_type' => 'weekly', 'rate' => 700, 'start_date' => '2027-03-01', 'end_date' => '2027-03-28', 'glide_row_id' => 'g'.uniqid(), 'last_alert_date' => '2027-03-08']);
        Billing::sync($job, CarbonImmutable::parse('2027-03-30'));
        $this->assertSame(['2027-03-15', '2027-03-22'], BillingLine::where('job_id', $job->id)->orderBy('period_start')->pluck('period_start')->map->toDateString()->all());
    }

    public function test_entries_of_imported_jobs_stay_when_the_start_date_setting_is_missing(): void
    {
        foreach ([null, '', 'today'] as $setting) {
            config(['billing.start_date' => $setting]);
            // As RJ-03339: daily, MOB and DEMOB never marked done.
            $daily = $this->job(['rental_type' => 'daily', 'rate' => 240, 'start_date' => '2026-12-25', 'end_date' => '2026-12-27', 'glide_row_id' => 'g'.uniqid(), 'last_alert_date' => '2026-12-24']);
            $monthly = $this->job(['start_date' => '2026-10-26', 'end_date' => '2027-01-25', 'glide_row_id' => 'g'.uniqid(), 'last_alert_date' => '2026-12-24']);
            foreach (['2026-12-25', '2026-12-26', '2026-12-27', '2026-12-28', '2027-01-05'] as $day) {
                $this->travelTo($day.' 08:00');
                Billing::sync($daily->fresh());
                Billing::sync($monthly->fresh());
            }
            foreach ([[$daily, '2026-12-25', '720.00'], [$monthly, '2026-12-26', '3000.00']] as [$job, $start, $amount]) {
                $all = BillingLine::where('job_id', $job->id)->get();
                $this->assertCount(1, $all, 'one entry, never removed and made again');
                $this->assertSame([$start, $amount, null, null], [$all[0]->period_start->toDateString(), $all[0]->amount_to_invoice, $all[0]->deleted_at, $all[0]->flag_note]);
            }
        }
    }

    public function test_removed_entries_come_back_once_and_are_flagged_when_days_may_be_invoiced_already(): void
    {
        config(['billing.start_date' => null]);
        $this->travelTo('2026-12-28 09:00');
        $make = function (array $line = []) {
            $job = $this->job(['rental_type' => 'daily', 'rate' => 240, 'start_date' => '2026-12-25', 'end_date' => '2026-12-27', 'glide_row_id' => 'g'.uniqid(), 'last_alert_date' => '2026-12-24']);
            $base = ['job_id' => $job->id, 'period_start' => '2026-12-26', 'period_end' => '2026-12-27', 'due_date' => '2026-12-26', 'rental_type' => 'daily', 'rate' => 240, 'amount_to_invoice' => 480];
            BillingLine::create($line + $base + ($line ? [] : ['deleted_at' => '2026-12-27 05:40:09', 'deleted_by' => 'Billing']));
            Billing::sync($job->fresh());
            Billing::sync($job->fresh());

            return BillingLine::where('job_id', $job->id)->whereNull('deleted_at')->where('invoiced', false)->where('manual', false)->get();
        };
        // Removed by the app: back in full, nothing to check.
        $back = $make();
        $this->assertSame([['720.00', null]], $back->map(fn ($l) => [$l->amount_to_invoice, $l->flag_note])->all());
        // 26-27 Dec already invoiced: only 25 Dec is added, to check.
        $back = $make(['invoiced' => true, 'invoice_no' => 'TIV-9', 'invoiced_amount' => 480]);
        $this->assertSame([['2026-12-25', '2026-12-25', '240.00']], $back->map(fn ($l) => [$l->period_start->toDateString(), $l->period_end->toDateString(), $l->amount_to_invoice])->all());
        $this->assertStringContainsString('TIV-9', $back[0]->flag_note);
        // Invoiced by hand meanwhile, or an entry deleted by accounts: back, to check.
        $this->assertStringContainsString('manually added for this job (TIV-10)', $make(['manual' => true, 'invoiced' => true, 'invoice_no' => 'TIV-10', 'invoiced_amount' => 700])[0]->flag_note);
        $this->assertStringContainsString('Yenne deleted', $make(['deleted_at' => '2026-12-26 10:00', 'deleted_by' => 'Yenne'])[0]->flag_note);
        // The very entry deleted by accounts stays deleted.
        $this->assertCount(0, $make(['period_start' => '2026-12-25', 'due_date' => '2026-12-25', 'deleted_at' => '2026-12-26 10:00', 'deleted_by' => 'Yenne']));
    }

    /** Live entries the engine made, as [first day, last day, amount]. */
    private function entries(RentalJob $job): array
    {
        return BillingLine::where('job_id', $job->id)->whereNull('deleted_at')->whereNull('credit_for_id')->where('manual', false)->orderBy('period_start')->get()
            ->map(fn ($l) => [$l->period_start->toDateString(), $l->period_end->toDateString(), (float) $l->amount_to_invoice])->all();
    }

    private function glideJob(string $start, string $end, array $attrs = []): RentalJob
    {
        return $this->job($attrs + ['start_date' => $start, 'end_date' => $end, 'glide_row_id' => 'g'.uniqid(), 'last_alert_date' => '2026-12-24', 'glide_end_date' => $end]);
    }

    public function test_extending_an_imported_rental_adds_its_entry(): void
    {
        // As RJ-03252: ended 22 Dec in Glide, extended on 28 Dec to 22 Jan.
        $this->travelTo('2026-12-28 08:40');
        $sales = $this->person('sales');
        $job = $this->glideJob('2026-10-23', '2026-12-22', ['rate' => 2000, 'sales_pic' => $sales->name]);
        Billing::sync($job);
        $this->assertSame([], $this->entries($job), 'nothing extra while the end date is the one Glide billed');
        $this->actingAs($sales)->post("/rental/{$job->id}/dates", ['field' => 'end', 'date' => '2027-01-22'])
            ->assertSessionHas('status', 'End date changed to 22 Jan 2027. 1 new entry added to To invoice.');
        $this->assertSame([['2026-12-23', '2027-01-22', 2000.0]], $this->entries($job));
        $this->actingAs($this->person('accounts'))->get('/accounts?q='.$job->machine->unit_id)->assertSee('2,000.00');

        // Ended inside a month: Glide billed 23 Dec - 5 Jan, the app bills the rest of the month from 6 Jan.
        $job = $this->glideJob('2026-10-23', '2027-01-05', ['rate' => 3000]);
        $job->update(['end_date' => '2027-02-10']);
        Billing::sync($job->fresh());
        $this->assertSame([], $this->entries($job), 'the extra days have not started');
        Billing::sync($job->fresh(), CarbonImmutable::parse('2027-01-23'));
        $this->assertSame([['2027-01-06', '2027-01-22', 1600.0], ['2027-01-23', '2027-02-10', 1900.0]], $this->entries($job));

        // Weekly and daily.
        $weekly = $this->glideJob('2026-12-16', '2026-12-22', ['rental_type' => 'weekly', 'rate' => 700]);
        $daily = $this->glideJob('2026-12-20', '2026-12-22', ['rental_type' => 'daily', 'rate' => 100]);
        foreach ([$weekly, $daily] as $j) {
            $j->update(['end_date' => '2026-12-27']);
            Billing::sync($j->fresh());
            $this->assertSame([['2026-12-23', '2026-12-27', 500.0]], $this->entries($j));
        }
    }

    public function test_an_extension_already_invoiced_manually_gets_no_second_entry(): void
    {
        $this->travelTo('2026-12-29 09:00');
        $make = function (array $line) {
            $job = $this->glideJob('2026-10-23', '2026-12-22', ['rate' => 2000]);
            $job->update(['end_date' => '2027-01-22']);
            BillingLine::create($line + ['job_id' => $job->id, 'manual' => true, 'invoiced' => true, 'invoice_no' => 'TIV1226/060', 'due_date' => '2026-12-23',
                'period_start' => '2026-12-23', 'period_end' => '2027-01-22', 'amount_to_invoice' => 2000, 'invoiced_amount' => 2000]);
            Billing::sync($job->fresh());
            Billing::sync($job->fresh());

            return $job;
        };
        $job = $make([]);
        $this->assertSame([], $this->entries($job));
        $this->actingAs($this->person('admin'))->get("/rental/{$job->id}")->assertSee('manually added')->assertDontSee('added by hand');
        // Another amount, or no period: could be something else (transport), so the entry is made, to check.
        foreach ([['amount_to_invoice' => 350, 'invoiced_amount' => 350], ['period_start' => null, 'period_end' => null]] as $line) {
            $job = $make($line);
            $this->assertSame([['2026-12-23', '2027-01-22', 2000.0]], $this->entries($job));
            $this->assertStringContainsString('TIV1226/060', BillingLine::where('job_id', $job->id)->where('manual', false)->value('flag_note'));
        }
    }

    public function test_extending_after_a_short_last_period_was_invoiced_bills_the_rest(): void
    {
        $job = $this->job(['start_date' => '2027-03-01', 'end_date' => '2027-03-10']);
        Billing::sync($job, CarbonImmutable::parse('2027-03-01'));
        $issue = fn () => BillingLine::where('job_id', $job->id)->whereNull('deleted_at')->where('invoiced', false)->get()->each(fn ($l) => $l->update(['invoiced' => true, 'invoice_no' => 'T'.$l->id, 'invoiced_amount' => $l->amount_to_invoice]));
        $issue();
        $job->update(['end_date' => '2027-03-20']);
        Billing::sync($job->fresh(), CarbonImmutable::parse('2027-03-11'));
        $this->assertSame([['2027-03-01', '2027-03-10', 1000.0], ['2027-03-11', '2027-03-20', 1000.0]], $this->entries($job));
        // Extended again before that entry is issued: the entry grows. A whole month never costs more than the rate.
        $job->update(['end_date' => '2027-04-05']);
        Billing::sync($job->fresh(), CarbonImmutable::parse('2027-04-01'));
        $this->assertSame([['2027-03-01', '2027-03-10', 1000.0], ['2027-03-11', '2027-03-31', 2000.0], ['2027-04-01', '2027-04-05', 500.0]], $this->entries($job));
        $issue();
        // Ended early: the credit for the extra days counts from the first day of the month.
        $job->update(['end_date' => '2027-03-20']);
        $credits = Billing::creditEarlyEnd($job->fresh(), CarbonImmutable::parse('2027-04-05'), CarbonImmutable::parse('2027-03-20'), 'T');
        $this->assertSame([-1000.0, -500.0], array_map(fn ($c) => (float) $c->amount_to_invoice, $credits));
    }

    public function test_accounts_record_invoice_payment_and_credit_note(): void
    {
        $job = $this->job(['start_date' => today()->toDateString(), 'end_date' => today()->addMonths(2)->toDateString()]);
        Billing::sync($job);
        $line = BillingLine::where('job_id', $job->id)->firstOrFail();
        $acc = $this->person('accounts');

        $this->actingAs($acc)->get('/accounts?q='.$job->machine->unit_id)->assertOk()->assertSee($job->machine->unit_id)->assertSee('Due today');
        $this->actingAs($acc)->get("/accounts/{$line->id}")->assertOk()->assertSee('View Invoice')->assertSee('Record invoice')->assertDontSee('Save invoice')->assertDontSee('Add Payment');
        $this->actingAs($acc)->get("/accounts/{$line->id}/edit")->assertOk()->assertSee('Save invoice');

        $this->actingAs($acc)->from("/accounts/{$line->id}")->post("/accounts/{$line->id}/invoice", ['invoiced' => '1'])->assertSessionHasErrors(['invoice_no', 'invoiced_amount']);

        // Made but not issued yet: saved, still in To invoice.
        $this->actingAs($acc)->from("/accounts/{$line->id}")->post("/accounts/{$line->id}/invoice", [
            'invoiced' => '0', 'invoice_no' => 'TIV1226/099', 'invoiced_amount' => '3000', 'remarks' => 'RENTAL PERIOD: 1 MONTH',
        ])->assertSessionHas('status');
        $this->assertFalse($line->fresh()->invoiced);
        $this->assertNull($line->fresh()->invoice_first_at);
        $this->assertSame('RENTAL PERIOD: 1 MONTH', $line->fresh()->remarks);
        $this->actingAs($acc)->get('/accounts?q='.$job->machine->unit_id)->assertSee('Not issued · TIV1226/099');

        $this->actingAs($acc)->from("/accounts/{$line->id}")->post("/accounts/{$line->id}/invoice", [
            'invoiced' => '1', 'invoice_no' => 'TIV1226/099', 'invoice_date' => today()->subDays(40)->toDateString(), 'invoiced_amount' => '3000', 'payment_term_days' => '30',
        ])->assertRedirect("/accounts/{$line->id}");
        $this->actingAs($acc)->get('/accounts?tab=payment_overdue&q='.$job->machine->unit_id)->assertSee('TIV1226/099');

        $this->actingAs($acc)->post("/accounts/{$line->id}/cn", ['cn_no' => 'CN-1', 'cn_date' => today()->toDateString(), 'cn_amount' => '200']);
        // Paid in two parts: Add Payment shows until the balance is zero.
        $this->actingAs($acc)->get("/accounts/{$line->id}")->assertSee('Add Payment')->assertSee('No payment recorded yet');
        $this->actingAs($acc)->get("/accounts/{$line->id}/payments/new")->assertOk()->assertSee('2800.00');
        $this->actingAs($acc)->post("/accounts/{$line->id}/payments", ['payment_date' => today()->toDateString(), 'amount' => '3000'])->assertSessionHasErrors('amount');
        $this->actingAs($acc)->post("/accounts/{$line->id}/payments", ['payment_date' => today()->toDateString(), 'amount' => '1000', 'reference' => 'IBG-111'])
            ->assertRedirect("/accounts/{$line->id}");
        $this->assertFalse($line->fresh()->payment_received);
        $this->actingAs($acc)->get('/accounts?tab=payment_overdue&q='.$job->machine->unit_id)->assertSee('1,800.00'); // balance
        $this->actingAs($acc)->get("/accounts/{$line->id}")->assertSee('Partially paid')->assertSee('IBG-111')->assertSee('Add Payment');
        $this->actingAs($acc)->post("/accounts/{$line->id}/payments", ['payment_date' => today()->toDateString(), 'amount' => '1800', 'reference' => 'IBG-222']);
        $this->assertTrue($line->fresh()->payment_received);
        $this->assertSame(today()->toDateString(), $line->fresh()->payment_date->toDateString());
        $this->actingAs($acc)->get("/accounts/{$line->id}")->assertSee('Paid')->assertDontSee('Add Payment')->assertSee('IBG-222');
        $this->actingAs($acc)->get('/accounts?tab=payment_received&q='.$job->machine->unit_id)->assertSee('TIV1226/099')->assertSee('CN RM 200.00');
        $this->assertEquals(2800, DB::table('invoice_status')->where('id', $line->id)->value('net_amount'));
        $this->actingAs($acc)->get('/payments')->assertOk()->assertSee('TIV1226/099')->assertSee('1,800.00')->assertSee('IBG-222');
        $this->actingAs($acc)->get('/payments?sort=amount&dir=asc')->assertOk()->assertSeeInOrder(['IBG-111', 'IBG-222']);
        $this->actingAs($acc)->get('/payments?sort=amount&dir=desc&q=IBG')->assertOk()->assertSeeInOrder(['IBG-222', 'IBG-111']);
        $this->actingAs($acc)->get('/accounts?tab=all&sort=balance&dir=desc')->assertOk();
        $this->actingAs($acc)->get('/accounts?sort=bogus')->assertOk();
        $this->actingAs($acc)->get('/payments?tab=this_month&q=TIV1226/099')->assertOk()->assertSee('TIV1226/099');
        $this->actingAs($acc)->get('/payments?from=2000-01-01&to=2000-01-31')->assertOk()->assertDontSee('TIV1226/099');
        $this->actingAs($acc)->get('/accounts?tab=all&q='.$job->machine->unit_id.'&client='.urlencode((string) $line->fresh()->client_name))->assertOk()->assertSee('TIV1226/099');
        $this->actingAs($acc)->get('/back-charges')->assertOk()->assertSee('Backcharge');
        $this->actingAs($acc)->get('/accounts?q='.$job->machine->unit_id)->assertSee('Credit Notes')->assertSee('Payments');
        $this->actingAs($this->person('logistics'))->get('/payments')->assertForbidden();
        $this->actingAs($this->person('logistics'))->get('/back-charges')->assertForbidden();

        $this->actingAs($acc)->post("/accounts/{$line->id}/invoice", ['invoiced' => '0', 'invoice_no' => 'TIV1226/099'])->assertSessionHas('error'); // payment first
        foreach (Payment::where('line_id', $line->id)->get() as $p) {
            $this->actingAs($acc)->delete("/accounts/{$line->id}/payments/{$p->id}")->assertRedirect("/accounts/{$line->id}");
        }
        $this->assertFalse($line->fresh()->payment_received);
        $this->actingAs($acc)->post("/accounts/{$line->id}/invoice", ['invoiced' => '0', 'invoice_no' => 'TIV1226/099']);
        $this->assertFalse($line->fresh()->invoiced);

        $sales = $this->person('sales'); // view only on accounts
        $this->actingAs($sales)->get("/accounts/{$line->id}")->assertOk()->assertDontSee('Record invoice')->assertDontSee('Add Payment');
        $this->actingAs($sales)->get("/accounts/{$line->id}/edit")->assertForbidden();
        $this->actingAs($sales)->post("/accounts/{$line->id}/invoice", ['invoice_no' => 'X'])->assertForbidden();
        $this->actingAs($this->person('logistics'))->get('/accounts?q='.$job->machine->unit_id)->assertForbidden();
    }

    public function test_hand_made_invoice_delete_and_cn_page(): void
    {
        $job = $this->job(['start_date' => today()->toDateString(), 'end_date' => today()->addMonths(2)->toDateString()]);
        Billing::sync($job);
        $acc = $this->person('accounts');
        $this->actingAs($acc)->get('/accounts/new')->assertOk()->assertSee('New Invoice');
        $this->actingAs($acc)->get('/accounts/new?job='.$job->number())->assertOk()->assertSee($job->number());
        $this->actingAs($acc)->post('/accounts', ['job' => 'RJ-99999999', 'due_date' => today()->toDateString(), 'amount' => '100', 'remarks' => 'x'])->assertSessionHasErrors('job');
        $this->actingAs($acc)->post('/accounts', ['job' => $job->number(), 'due_date' => today()->toDateString(), 'amount' => '350', 'remarks' => 'Extra transport'])->assertSessionHas('status');
        $manual = BillingLine::where('job_id', $job->id)->where('manual', true)->firstOrFail();
        $this->assertEquals(350, $manual->amount_to_invoice);

        // The billing engine leaves it alone, even when the job changes.
        $job->update(['end_date' => today()->addMonths(3)->toDateString(), 'rate' => 5000]);
        Billing::sync($job->fresh());
        $this->assertEquals(350, $manual->fresh()->amount_to_invoice);
        $this->assertNull($manual->fresh()->deleted_at);

        // To invoice: can be deleted from the view page.
        $this->actingAs($acc)->get("/accounts/{$manual->id}")->assertSee('Delete')->assertSee('Extra transport');
        $this->actingAs($acc)->delete("/accounts/{$manual->id}")->assertRedirect()->assertSessionHas('status');
        $this->assertNotNull($manual->fresh()->deleted_at);

        // Issue CN from the invoice: entered on the credit note page, not on the invoice edit page.
        $line = BillingLine::where('job_id', $job->id)->where('manual', false)->whereNull('deleted_at')->firstOrFail();
        $this->actingAs($acc)->post("/accounts/{$line->id}/invoice", ['invoiced' => '1', 'invoice_no' => 'TIV-CN', 'invoice_date' => today()->toDateString(), 'invoiced_amount' => '3000']);
        $this->actingAs($acc)->get("/accounts/{$line->id}/edit")->assertSee('Issue CN')->assertDontSee('name="cn_no"', false);
        $this->actingAs($acc)->get("/credit-notes/{$line->id}")->assertRedirect("/credit-notes/{$line->id}/edit");
        $this->actingAs($acc)->post("/accounts/{$line->id}/cn", ['cn_no' => 'CN-9', 'cn_date' => today()->toDateString(), 'cn_amount' => '5000'])->assertSessionHasErrors('cn_amount');
        $this->actingAs($acc)->post("/accounts/{$line->id}/cn", ['cn_no' => 'CN-9', 'cn_date' => today()->toDateString(), 'cn_amount' => '300', 'cn_remarks' => 'Breakdown 3 days'])
            ->assertRedirect("/credit-notes/{$line->id}");
        $this->actingAs($acc)->get("/credit-notes/{$line->id}")->assertOk()->assertSee('CN-9')->assertSee('Breakdown 3 days')->assertSee('2,700.00');
        // Edited later: the new reason is kept and shown on both pages.
        $this->actingAs($acc)->post("/accounts/{$line->id}/cn", ['cn_no' => 'CN-9', 'cn_date' => today()->toDateString(), 'cn_amount' => '300', 'cn_remarks' => 'Breakdown 4 days, revised']);
        $this->assertSame('Breakdown 4 days, revised', $line->fresh()->cn_remarks);
        $this->actingAs($acc)->get("/credit-notes/{$line->id}")->assertSee('Breakdown 4 days, revised');
        $this->actingAs($acc)->get("/credit-notes/{$line->id}/edit")->assertSee('Breakdown 4 days, revised');
        $this->actingAs($acc)->get("/accounts/{$line->id}")->assertSee("/credit-notes/{$line->id}", false);
        $this->actingAs($acc)->get('/credit-notes')->assertSee("/credit-notes/{$line->id}", false);
    }

    public function test_early_end_makes_a_credit_line_and_flags_the_invoice(): void
    {
        $sales = $this->person('sales');
        $job = $this->job(['start_date' => today()->toDateString(), 'end_date' => today()->addMonths(2)->toDateString(), 'rate' => 3000, 'sales_pic' => $sales->name]);
        Billing::sync($job);
        $line = BillingLine::where('job_id', $job->id)->orderBy('period_start')->firstOrFail();
        $acc = $this->person('accounts');
        $this->actingAs($acc)->post("/accounts/{$line->id}/invoice", [
            'invoiced' => '1', 'invoice_no' => 'TIV-EARLY', 'invoice_date' => today()->toDateString(), 'invoiced_amount' => '3000', 'payment_term_days' => '30',
        ]);

        $newEnd = today()->addDays(9); // 10 days used of the first month
        $this->actingAs($sales)->post("/rental/{$job->id}/dates", ['field' => 'end', 'date' => $newEnd->toDateString(), 'confirm_early' => '1'])
            ->assertSessionHas('status');

        $line->refresh();
        $this->assertStringContainsString('autogenerated remarks : The end date was changed from', $line->flag_note);
        $this->assertNull($line->flag_ack_at);
        $credit = BillingLine::where('credit_for_id', $line->id)->firstOrFail();
        $periodDays = CarbonImmutable::parse($line->period_start)->diffInDays(CarbonImmutable::parse($line->period_end)) + 1;
        $kept = round(3000 * 10 / 30, 2);
        $this->assertEqualsWithDelta(-min(3000, 3000 - $kept), (float) $credit->amount_to_invoice, 0.01, "period of {$periodDays} days");
        $this->assertNotNull($credit->flag_note);
        $this->assertSame(0, BillingLine::where('job_id', $job->id)->where('period_start', '>', $newEnd->toDateString())->whereNull('credit_for_id')->whereNull('deleted_at')->count(), 'no lines after the new end');

        $this->actingAs($acc)->get('/accounts?flagged=1')->assertSee('Credit note to issue');
        $this->actingAs($acc)->get('/accounts?q='.$job->machine->unit_id)->assertDontSee('Credit note to issue');
        $this->actingAs($acc)->get('/credit-notes')->assertOk()->assertSee('To issue')->assertSee('TIV-EARLY')->assertSee(number_format(-$credit->amount_to_invoice, 2));
        $this->actingAs($acc)->get("/accounts/{$line->id}")->assertSee("/credit-notes/{$credit->id}", false);
        $this->actingAs($acc)->get("/accounts/{$credit->id}")->assertRedirect("/credit-notes/{$credit->id}");
        $this->actingAs($acc)->get("/credit-notes/{$credit->id}")->assertOk()->assertSee('View Credit Note')->assertSee('TIV-EARLY')->assertSee('Issue CN');
        $this->actingAs($acc)->get("/credit-notes/{$credit->id}/edit")->assertOk()->assertSee('Issue Credit Note');
        $this->actingAs($acc)->post("/accounts/{$credit->id}/cn", ['cn_no' => 'CN-EARLY', 'cn_date' => today()->toDateString(), 'cn_amount' => (string) -$credit->amount_to_invoice]);
        $this->assertSame('CN-EARLY', $line->fresh()->cn_no);
        $this->assertSame(0, InvoiceLine::atStage('to_be_invoiced')->where('id', $credit->id)->count(), 'off To invoice once the CN is recorded');
        $this->actingAs($acc)->get('/credit-notes?cn=issued')->assertOk()->assertSee('CN-EARLY')->assertSee('TIV-EARLY');
        $this->assertSame(1, InvoiceLine::creditNotes('issued')->where('cn_no', 'CN-EARLY')->count(), 'listed once, not twice');
    }

    public function test_job_page_billing_follows_a_new_job_and_summary_email_goes_to_accounts(): void
    {
        Mail::fake();
        config(['billing.summary_to' => 'accounts@equip-inc.com']);
        $sales = $this->person('sales');
        $m = Machine::forceCreate(['unit_id' => 'BE'.uniqid(), 'model' => 'GS-1930', 'machine_type' => 'scissor_lift', 'in_fleet' => true]);
        $this->actingAs($sales)->post('/rental', [
            'client_name' => 'ACME BILLING SDN BHD', 'machine_id' => $m->id, 'status' => 'confirmed', 'start_date' => today()->toDateString(),
            'end_date' => today()->addDays(9)->toDateString(), 'rental_type' => 'weekly', 'rate' => '700', 'transport' => 'delivery',
        ]);
        $job = RentalJob::where('machine_id', $m->id)->firstOrFail();
        $this->assertSame(['700.00'], BillingLine::where('job_id', $job->id)->pluck('amount_to_invoice')->all());
        $this->actingAs($sales)->get("/rental/{$job->id}")->assertSee('RM 700.00')->assertSee('To invoice');

        $this->assertSame(['accounts@equip-inc.com'], DailySummary::recipients());
        Mail::assertSent(InvoiceSummary::class, 1); // as soon as the new job is saved
        $this->artisan('billing:daily')->assertSuccessful();
        Mail::assertSent(Mailable::class, fn ($mail) => $mail->hasTo('accounts@equip-inc.com'));
    }

    public function test_daily_to_invoice_email_matches_the_non_mmhe_list(): void
    {
        Mail::fake();
        $this->travelTo(today()->setTime(11, 52));
        DB::table('invoice_lines')->update(['deleted_at' => now(), 'deleted_by' => 'x']);
        $me = $this->person('accounts');
        $job = function (string $client, int $daysAgo, array $more = []) {
            $id = DB::table('clients')->insertGetId(['name' => $client]);

            return $this->job($more + ['client_id' => $id, 'start_date' => today()->subDays($daysAgo)->toDateString(), 'end_date' => today()->addDays(3)->toDateString(), 'rental_type' => 'daily', 'rate' => 100]);
        };
        // Nothing opened the app today: the email makes the day's entries itself (it said 0 on 31 Dec 2026).
        $now = $job('OXXIE & CO', 0);
        $late = $job('LATE CLIENT', 2);
        $mmhe = $job('MMHE CLIENT', 0, ['mmhe' => true, 'mmhe_project' => 'P']);
        $job('MMHE CLIENT 2', 1, ['mmhe' => true, 'mmhe_project' => 'P']);
        $future = BillingLine::create(['client_name' => 'FUTURE CLIENT', 'due_date' => today()->addDay(), 'amount_to_invoice' => 5, 'manual' => true]);
        DailySummary::send($me->email);

        Mail::assertSent(InvoiceSummary::class, function ($m) use ($now, $late, $future) {
            $html = $m->render();
            $this->assertSame('To invoice, '.today()->format('j M Y').': 1 due today, 1 late', $m->envelope()->subject);
            $this->assertStringContainsString('Client: OXXIE &amp; CO, Machine: '.$now->machine->unit_id.', Amount: RM 400.00</li>', $html);
            $this->assertStringContainsString('Client: LATE CLIENT, Machine: '.$late->machine->unit_id.', Amount: RM 600.00 (due '.today()->subDays(2)->format('j M Y').')', $html);
            $this->assertStringNotContainsString('MMHE CLIENT', $html);
            $this->assertStringNotContainsString($future->client_name, $html);
            $this->assertStringContainsString('there are <strong>2</strong> invoices to be issued', $html);
            $this->assertStringContainsString('/accounts?jobs=non_mmhe&amp;tab=to_be_invoiced', $html);

            return true;
        });
        $this->actingAs($me)->get('/accounts?jobs=non_mmhe&tab=to_be_invoiced')->assertOk()
            ->assertSee($now->machine->unit_id)->assertSee($late->machine->unit_id)->assertDontSee($mmhe->machine->unit_id);
    }

    public function test_to_invoice_email_every_morning_and_when_an_entry_is_added(): void
    {
        DB::table('staff')->update(['active' => false]);
        DB::table('app_settings')->where('name', 'like', 'invoice_%')->delete();
        DB::table('invoice_lines')->update(['deleted_at' => now(), 'deleted_by' => 'x']);
        Settings::flush();
        $acc = $this->person('accounts');
        $box = Mail::mailer('array')->getSymfonyTransport();
        $box->flush();
        $sent = function () use ($box) {
            $out = $box->messages()->map(fn ($m) => [$m->getOriginalMessage()->getSubject(), $m->getOriginalMessage()->getHtmlBody()])->all();
            $box->flush();

            return $out;
        };
        $day = today()->format('j M Y');
        $renewal = $this->job(['start_date' => today()->toDateString(), 'end_date' => today()->addDays(20)->toDateString(), 'rental_type' => 'weekly', 'rate' => 700]);
        $mmhe = $this->job(['start_date' => today()->toDateString(), 'end_date' => today()->addDays(20)->toDateString(), 'mmhe' => true, 'mmhe_project' => 'P']);
        $add = fn (string $amount, RentalJob $job, int $days = 0) => $this->actingAs($acc)->post('/accounts', ['job' => $job->number(), 'due_date' => today()->addDays($days)->toDateString(), 'amount' => $amount, 'remarks' => 'Transport'])->assertSessionHasNoErrors();

        // Opened after midnight: the next period is there, its email waits for the morning.
        $this->travelTo(today()->setTime(0, 30));
        $this->actingAs($acc)->get('/accounts')->assertOk()->assertSee($renewal->machine->unit_id);
        $this->assertSame([], $sent());
        // An invoice added before 8 goes out at once, and only it is marked New.
        $add('88', $renewal);
        $mail = $sent();
        $this->assertCount(1, $mail);
        $this->assertSame('To invoice: '.$renewal->machine->unit_id, $mail[0][0]);
        $this->assertStringContainsString('Amount: RM 700.00', $mail[0][1]);
        $this->assertMatchesRegularExpression('/>New<[^\n]*RM 88\.00/', $mail[0][1]);
        $this->assertSame(1, substr_count($mail[0][1], '>New<'));

        // 8 AM: the whole list, once.
        $this->travelTo(today()->setTime(8, 0));
        $this->artisan('billing:daily')->assertSuccessful();
        $mail = $sent();
        $this->assertCount(1, $mail);
        $this->assertSame("To invoice, $day: 2 due today", $mail[0][0]);
        $this->assertStringContainsString('there is <strong>1</strong> invoice to be issued', $mail[0][1]);
        $this->assertStringNotContainsString('>New<', $mail[0][1]);
        $this->travelTo(today()->setTime(9, 0));
        $this->artisan('billing:daily')->assertSuccessful();
        $this->get('/accounts')->assertOk();
        // MMHE, or not due yet: no email of its own.
        $add('5', $mmhe);
        $add('6', $renewal, 1);
        $this->assertSame([], $sent());

        // The next day the 8 AM task does not run: the first page from 8:15 sends the list, late ones included, once.
        $this->travelTo(today()->addDay()->setTime(8, 5));
        $this->get('/accounts')->assertOk();
        $this->assertSame([], $sent());
        $this->travelTo(today()->setTime(8, 20));
        $this->get('/accounts')->assertOk();
        $this->get('/accounts')->assertOk();
        $this->assertSame(['To invoice, '.today()->format('j M Y').': 1 due today, 2 late'], array_column($sent(), 0));

        // Switched off: nothing goes out.
        Settings::set('invoice_daily_enabled', '0', 'x');
        $this->travelTo(today()->addDay()->setTime(9, 0));
        $add('7', $renewal);
        $this->artisan('billing:daily')->assertSuccessful();
        $this->assertSame([], $sent());
    }

    public function test_monthly_summary_counts_last_month(): void
    {
        $job = $this->job(['start_date' => '2027-01-05', 'end_date' => '2027-03-04']);
        Billing::sync($job, CarbonImmutable::parse('2027-02-10'));
        $lines = BillingLine::where('job_id', $job->id)->orderBy('period_start')->get();
        $lines[0]->update(['invoiced' => true, 'invoice_no' => 'A', 'invoice_date' => '2027-01-06', 'invoiced_amount' => 3000, 'payment_received' => true, 'payment_date' => '2027-01-20']);
        $lines[1]->update(['invoiced' => true, 'invoice_no' => 'B', 'invoice_date' => '2027-02-05', 'invoiced_amount' => 3000]);
        $d = MonthlySummary::data(CarbonImmutable::parse('2027-01-01'));
        $this->assertGreaterThanOrEqual(1, $d['invoiced']['n']);
        $this->assertGreaterThanOrEqual(3000, $d['paid']['total']);
        $html = (new MonthlyInvoiceSummary($d))->render();
        $this->assertStringContainsString('January 2027', $html);
    }

    public function test_monthly_report_spreadsheet_and_record_times(): void
    {
        $job = $this->job(['start_date' => '2027-01-05', 'end_date' => '2027-03-04']);
        Billing::sync($job, CarbonImmutable::parse('2027-01-05'));
        $line = BillingLine::where('job_id', $job->id)->firstOrFail();
        $acc = $this->person('accounts');

        $this->travelTo(CarbonImmutable::parse('2027-01-07 10:00'));
        $this->actingAs($acc)->post("/accounts/{$line->id}/invoice", ['invoiced' => '1', 'invoice_no' => 'TIV0127/001', 'invoice_date' => '2027-01-07', 'invoiced_amount' => '3000']);
        $this->travelTo(CarbonImmutable::parse('2027-01-09 11:00'));
        $this->actingAs($acc)->post("/accounts/{$line->id}/invoice", ['invoiced' => '1', 'invoice_no' => 'TIV0127/001R', 'invoice_date' => '2027-01-07', 'invoiced_amount' => '3000']);
        $line->refresh();
        $this->assertSame('2027-01-07 10:00', $line->invoice_first_at->format('Y-m-d H:i'), 'first record kept');
        $this->assertSame('2027-01-09 11:00', $line->invoice_updated_at->format('Y-m-d H:i'));
        $this->travelBack();

        $l = InvoiceLine::find($line->id);
        $this->assertSame(2, MonthlyReport::duration($l)); // due 5 Jan, first invoiced 7 Jan

        $res = $this->actingAs($acc)->get('/accounts/report?month=2027-01');
        $res->assertOk()->assertDownload('Monthly_Report_Jan2027.xlsx');
        $this->actingAs($this->person('logistics'))->get('/accounts/report?month=2027-01')->assertForbidden();

        $mail = new MonthlyInvoiceSummary(MonthlySummary::data(CarbonImmutable::parse('2027-01-01')));
        $this->assertCount(1, $mail->attachments());
    }

    private function issue(Staff $by, BillingLine $line, string $no): BillingLine
    {
        $this->actingAs($by)->post("/accounts/{$line->id}/invoice", ['invoiced' => '1', 'invoice_no' => $no, 'invoice_date' => today()->toDateString(), 'invoiced_amount' => $line->amount_to_invoice])->assertSessionHas('status');

        return $line->fresh();
    }

    public function test_an_issued_invoice_can_be_deleted_and_is_not_made_again(): void
    {
        $acc = $this->person('accounts');
        $job = $this->job(['start_date' => today()->toDateString(), 'end_date' => today()->addDays(20)->toDateString(), 'rental_type' => 'weekly', 'rate' => 950]);
        // Recorded twice, as in Glide: both lines carry the same invoice no.
        [$one, $two] = array_map(fn ($days) => BillingLine::create(['job_id' => $job->id, 'glide_row_id' => uniqid('g'), 'due_date' => today()->addDays($days), 'amount_to_invoice' => 2035.71,
            'invoiced' => true, 'invoiced_amount' => 2035.71, 'invoice_no' => 'TIV-DUP', 'invoice_date' => today(), 'machine_unit_id' => $job->machine->unit_id]), [0, 7]);

        $sales = $this->person('sales'); // view only on accounts
        $this->actingAs($sales)->get("/accounts/{$two->id}")->assertOk()->assertDontSee('Delete issued invoice');
        $this->actingAs($sales)->delete("/accounts/{$two->id}")->assertForbidden();
        $this->actingAs($acc)->get("/accounts/{$two->id}")->assertSee('Delete issued invoice TIV-DUP');
        $this->actingAs($acc)->get("/accounts/{$two->id}/edit")->assertSee('Delete invoice');
        $this->actingAs($acc)->followingRedirects()->delete("/accounts/{$two->id}")->assertOk()->assertSee('Issued invoice TIV-DUP')->assertSee('2,035.71');
        $this->assertSame($acc->name, $two->fresh()->deleted_by);
        $this->assertNull($one->fresh()->deleted_at);
        $this->actingAs($acc)->get("/accounts/{$two->id}")->assertNotFound();

        // One made by the app does not come back.
        $app = $this->job(['start_date' => today()->toDateString(), 'end_date' => today()->addDays(20)->toDateString()]);
        Billing::sync($app);
        $line = $this->issue($acc, BillingLine::where('job_id', $app->id)->firstOrFail(), 'TIV-APP');
        $this->actingAs($acc)->delete("/accounts/{$line->id}")->assertSessionHas('status');
        $this->assertSame(0, Billing::sync($app->fresh()));
        $this->assertSame(0, InvoiceLine::where('job_id', $app->id)->count());
    }

    public function test_an_issued_invoice_with_a_payment_or_credit_note_is_not_deleted(): void
    {
        $acc = $this->person('accounts');
        $job = $this->job(['start_date' => today()->toDateString(), 'end_date' => today()->addDays(20)->toDateString()]);
        Billing::sync($job);
        $line = $this->issue($acc, BillingLine::where('job_id', $job->id)->firstOrFail(), 'TIV-PAID');
        $this->actingAs($acc)->post("/accounts/{$line->id}/payments", ['payment_date' => today()->toDateString(), 'amount' => '100']);
        $this->actingAs($acc)->post("/accounts/{$line->id}/cn", ['cn_no' => 'CN-77', 'cn_date' => today()->toDateString(), 'cn_amount' => '50']);
        $this->actingAs($acc)->delete("/accounts/{$line->id}")->assertSessionHas('error', fn ($m) => str_contains($m, 'a payment and credit note CN-77'));
        $this->assertNull($line->fresh()->deleted_at);

        $this->actingAs($acc)->delete("/accounts/{$line->id}/payments/".Payment::where('line_id', $line->id)->value('id'));
        $this->actingAs($acc)->delete("/accounts/{$line->id}")->assertSessionHas('error');
        $this->actingAs($acc)->post("/accounts/{$line->id}/clear/cn");
        // A credit note still to issue goes with its invoice.
        $cn = BillingLine::create(['job_id' => $job->id, 'credit_for_id' => $line->id, 'due_date' => today(), 'amount_to_invoice' => -10]);
        $this->actingAs($acc)->delete("/accounts/{$line->id}")->assertSessionHas('status');
        $this->assertNotNull($line->fresh()->deleted_at);
        $this->assertNotNull($cn->fresh()->deleted_at);
    }

    public function test_deleting_an_issued_invoice_keeps_the_entry_for_the_extension(): void
    {
        $acc = $this->person('accounts');
        foreach (['monthly', 'daily'] as $type) {
            $job = $this->job(['start_date' => today()->subDays(10)->toDateString(), 'end_date' => today()->subDays(3)->toDateString(), 'rental_type' => $type, 'rate' => 300]);
            Billing::sync($job);
            $first = $this->issue($acc, BillingLine::where('job_id', $job->id)->firstOrFail(), 'TIV-EXT-'.$type);
            $job->update(['end_date' => today()->addDays(2)->toDateString()]);
            Billing::sync($job->fresh());
            $rest = BillingLine::where('job_id', $job->id)->where('invoiced', false)->whereNull('deleted_at')->firstOrFail();
            $this->actingAs($acc)->delete("/accounts/{$first->id}")->assertSessionHas('status');
            Billing::sync($job->fresh());
            $this->assertNull($rest->fresh()->deleted_at, $type);
            $this->assertSame([$rest->id], InvoiceLine::where('job_id', $job->id)->pluck('id')->all(), $type);
            $this->assertEquals($rest->amount_to_invoice, $rest->fresh()->amount_to_invoice, $type);
        }
    }

    public function test_the_same_invoice_no_on_the_same_job_is_warned_about(): void
    {
        $acc = $this->person('accounts');
        [$job, $other] = [$this->job(['start_date' => today()->toDateString(), 'end_date' => today()->toDateString()]), $this->job(['start_date' => today()->toDateString(), 'end_date' => today()->toDateString()])];
        $make = fn ($j) => BillingLine::create(['job_id' => $j->id, 'due_date' => today(), 'amount_to_invoice' => 950, 'manual' => true]);
        $save = fn ($l, $no, $more = []) => $this->actingAs($acc)->post("/accounts/{$l->id}/invoice", $more + ['invoiced' => '1', 'invoice_no' => $no, 'invoice_date' => today()->toDateString(), 'invoiced_amount' => '950']);
        [$a, $b, $c] = [$make($job), $make($job), $make($other)];

        $save($a, 'TIV-SAME')->assertSessionMissing('same_no');
        $save($c, 'TIV-SAME')->assertSessionMissing('same_no'); // another job
        $save($b, ' tiv-same')->assertRedirect("/accounts/{$b->id}/edit")->assertSessionHas('same_no', [$a->id]);
        $this->assertFalse($b->fresh()->invoiced);
        $save($b, 'TIV-SAME', ['invoiced' => '0'])->assertSessionHas('same_no'); // a draft too
        $this->followingRedirects();
        $save($b, 'TIV-SAME')->assertSee('Invoice TIV-SAME is already used on this job')->assertSee('Delete this entry')->assertSee('Save anyway');
        $this->followRedirects = false;

        $save($b, 'TIV-SAME', ['same_no_ok' => '1'])->assertSessionHas('status');
        $this->assertTrue($b->fresh()->invoiced);
        $save($b, 'TIV-SAME', ['remarks' => 'x'])->assertSessionMissing('same_no'); // number not changed: not asked again
        $this->assertSame('x', $b->fresh()->remarks);

        // Deleted entries do not count.
        $d = $make($job);
        BillingLine::whereIn('id', [$a->id, $b->id])->update(['deleted_at' => now(), 'deleted_by' => 'T']);
        $save($d, 'TIV-SAME')->assertSessionHas('status');
    }
}
