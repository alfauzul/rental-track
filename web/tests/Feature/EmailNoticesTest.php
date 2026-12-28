<?php

namespace Tests\Feature;

use App\Billing\DailySummary;
use App\Billing\MonthlySummary;
use App\Hr\Hr;
use App\Mail\InvoiceSummary;
use App\Mail\MonthlyInvoiceSummary;
use App\Models\Machine;
use App\Models\Staff;
use App\Support\EmailNotices;
use App\Support\Notify;
use App\Support\Settings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class EmailNoticesTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('staff')->update(['active' => false]);
        DB::table('app_settings')->where('name', 'like', 'email_%')->orWhere('name', 'like', 'invoice_%')->delete();
        config(['billing.summary_to' => '']);
        Settings::flush();
        Hr::flush();
    }

    private function person(string $role, array $more = []): Staff
    {
        return Staff::forceCreate($more + ['name' => ucfirst($role).' '.uniqid(), 'email' => $role.uniqid().'@equip-inc.com', 'role' => $role, 'active' => true])->fresh();
    }

    private function set(string $kind, bool $on, string $group, string $to = ''): void
    {
        EmailNotices::save($kind, $on, $group, Settings::emails($to), 'test');
    }

    /** Emails sent since the last call: [[to, ...], subject, body]. */
    private function sent(): array
    {
        $box = Mail::mailer('array')->getSymfonyTransport();
        $out = $box->messages()->map(fn ($m) => [
            array_map(fn ($a) => $a->getAddress(), $m->getOriginalMessage()->getTo()), $m->getOriginalMessage()->getSubject(), $m->getOriginalMessage()->getTextBody(),
        ])->all();
        $box->flush();

        return $out;
    }

    /** @return array{Staff, Staff} worker, supervisor */
    private function team(): array
    {
        $boss = $this->person('sales', ['name' => 'Boss']);
        $worker = $this->person('service', ['name' => 'Wan']);
        Hr::syncPeople();
        DB::table('hr_profiles')->where('staff_id', $boss->id)->update(['role' => 'supervisor']);
        DB::table('hr_profiles')->where('staff_id', $worker->id)->update(['supervisor_id' => $boss->id, 'work_type' => 'office']);

        return [$worker, $boss];
    }

    private function leave(Staff $as, string $type, int $day): int
    {
        $y = (int) date('Y') + 1;
        $d = "$y-03-".sprintf('%02d', $day);
        DB::table('hr_holidays')->where('hdate', $d)->delete();
        $this->actingAs($as)->post(route('hr.api', 'leave_add'), ['type' => $type, 'start_date' => $d, 'end_date' => $d, 'days' => 1,
            'attachment' => \Illuminate\Http\UploadedFile::fake()->image('mc.jpg')], ['Accept' => 'application/json'])->assertOk();

        return (int) DB::table('hr_leaves')->where('user_id', $as->id)->where('start_date', $d)->value('id');
    }

    public function test_only_admins_open_it_and_every_email_is_listed(): void
    {
        $admin = $this->person('admin');
        $page = $this->actingAs($admin)->get('/settings/emails')->assertOk()->assertSee('Set or reset password');
        foreach (EmailNotices::KINDS as $kind => $k) {
            $page->assertSee($k[1])->assertSee("e[$kind][on]", false);
        }
        $this->get('/settings/accounts')->assertRedirect('/settings/emails');
        foreach (['accounts', 'view_only'] as $role) {
            $this->actingAs($this->person($role))->get('/settings/emails')->assertForbidden();
            $this->post('/settings/emails', ['e' => ['invoice_daily' => ['default' => 'none', 'to' => 'x@y.com']]])->assertForbidden();
            $this->post('/settings/emails/test/invoice_daily')->assertForbidden();
        }
    }

    public function test_saving_and_checks(): void
    {
        $admin = $this->person('admin');
        $save = fn (array $row, string $kind = 'invoice_daily') => $this->actingAs($admin)->from('/settings/emails')->post('/settings/emails', ['e' => [$kind => $row]]);
        $save(['on' => '1', 'default' => 'none', 'to' => 'a@equip-inc.com; not-an-email'])->assertSessionHasErrors('e.invoice_daily.to');
        $this->get('/settings/emails')->assertSee('not-an-email'); // what was typed is still there
        $save(['on' => '1', 'default' => 'none', 'to' => ''])->assertSessionHasErrors('e.invoice_daily.to');
        $save(['on' => '1', 'default' => 'requester', 'to' => ''])->assertSessionHasErrors('e.invoice_daily.to');
        $save(['on' => ['x'], 'default' => ['none'], 'to' => 'a@b.com'])->assertSessionHasErrors('e.invoice_daily.to');
        $this->assertNull(Settings::get('invoice_daily_to'));

        $save(['on' => '1', 'default' => 'none', 'to' => ' A@equip-inc.com ;b@equip-inc.com;'])->assertRedirect('/settings/emails')->assertSessionHasNoErrors();
        $this->assertSame(['a@equip-inc.com', 'b@equip-inc.com'], DailySummary::recipients());
        $save(['default' => 'none'])->assertSessionHasNoErrors();
        $this->assertFalse(DailySummary::enabled());
        $this->assertSame([], DailySummary::recipients());
    }

    public function test_invoice_emails_keep_the_settings_from_before(): void
    {
        $acc = $this->person('accounts');
        $this->assertTrue(DailySummary::enabled());
        $this->assertSame([$acc->email], DailySummary::recipients());
        $this->assertFalse(MonthlySummary::enabled());

        // Saved on the old Account settings tab: exactly those people, nobody added.
        Settings::set('invoice_daily_to', 'x@equip-inc.com', 'zul');
        Settings::set('invoice_monthly_enabled', '1', 'zul');
        Settings::set('invoice_monthly_to', 'boss@equip-inc.com', 'zul');
        $this->assertSame(['x@equip-inc.com'], DailySummary::recipients());
        $this->assertTrue(MonthlySummary::enabled());
        $this->assertSame(['boss@equip-inc.com'], MonthlySummary::recipients());

        // The default recipient and added people together, nobody twice.
        $this->set('invoice_daily', true, 'accounts_edit', 'x@equip-inc.com; '.$acc->email);
        $this->assertSame([$acc->email, 'x@equip-inc.com'], DailySummary::recipients());
        // Someone who left stops getting it.
        $acc->forceFill(['active' => false])->save();
        $this->assertSame(['x@equip-inc.com'], DailySummary::recipients());
    }

    public function test_accounts_emails_skip_colleagues_without_accounts_access(): void
    {
        $svc = $this->person('service');
        $view = $this->person('service');
        DB::table('staff_access')->insert(['staff_id' => $view->id, 'module' => 'accounts', 'level' => 'view']);
        $admin = $this->person('admin');
        DB::table('staff_access')->insert(['staff_id' => $admin->id, 'module' => 'accounts', 'level' => 'none']);
        $to = implode('; ', [$svc->email, $view->email, 'inbox@outside.com']);
        foreach (['accounts', 'accounts_deleted', 'invoice_daily', 'invoice_monthly'] as $kind) {
            $this->set($kind, true, 'admins', $to);
            $this->assertEqualsCanonicalizing([$view->email, 'inbox@outside.com'], EmailNotices::recipients($kind), $kind);
        }
        $this->set('service_call_new', true, 'none', $to);
        $this->assertContains($svc->email, EmailNotices::recipients('service_call_new'));
        $this->sent();
        $this->actingAs($admin)->from('/settings/emails')->post('/settings/emails/test/invoice_daily')->assertSessionHas('error');
        $this->assertSame([], $this->sent());
    }

    public function test_test_emails_go_to_the_admin_only(): void
    {
        Mail::fake();
        $admin = $this->person('admin');
        $this->person('accounts');
        $this->set('invoice_monthly', false, 'none', 'boss@equip-inc.com');
        $this->actingAs($admin)->from('/settings/emails')->post('/settings/emails/test/invoice_monthly', ['e' => ['mob_done' => ['to' => 'typed@x.com']]])->assertSessionHas('status');
        Mail::assertSent(MonthlyInvoiceSummary::class, fn ($m) => $m->hasTo($admin->email) && ! $m->hasTo('boss@equip-inc.com'));
        $this->get('/settings/emails')->assertSee('typed@x.com');
        $this->post('/settings/emails/test/invoice_daily')->assertSessionHas('status');
        Mail::assertSent(InvoiceSummary::class, fn ($m) => count($m->to) === 1 && $m->hasTo($admin->email));
        $this->post('/settings/emails/test/nothing')->assertNotFound();
    }

    public function test_sample_of_every_other_email(): void
    {
        $admin = $this->person('admin');
        $this->sent();
        foreach (array_diff(array_keys(EmailNotices::KINDS), ['invoice_daily', 'invoice_monthly']) as $kind) {
            EmailNotices::test($kind, $admin);
            $this->assertSame([[$admin->email]], array_column($this->sent(), 0));
        }
    }

    public function test_leave_emails_go_to_supervisor_and_copies_hide_the_kind_of_leave(): void
    {
        [$worker, $boss] = $this->team();
        $this->sent();
        $id = $this->leave($worker, 'medical', 2);
        $mail = $this->sent();
        $this->assertSame([[$boss->email]], array_column($mail, 0));
        $this->assertStringContainsString('requested medical leave', $mail[0][2]);
        $this->assertStringContainsString('/hr/approvals', $mail[0][2]);

        $this->set('leave_request', true, 'approver', 'office@equip-inc.com; '.$boss->email);
        $this->set('leave_decision', true, 'requester', 'office@equip-inc.com');
        $this->leave($worker, 'medical', 3);
        $mail = $this->sent();
        $this->assertSame([[$boss->email], ['office@equip-inc.com']], array_column($mail, 0));
        $this->assertStringNotContainsStringIgnoringCase('medical', $mail[1][1].$mail[1][2]);
        $this->assertStringContainsString('Wan has requested leave:', $mail[1][2]);
        $this->assertStringContainsString('waiting for approval by Boss', $mail[1][2]);

        $this->actingAs($boss)->postJson(route('hr.api', 'decide'), ['kind' => 'lv', 'id' => $id, 'decision' => 'rejected', 'note' => 'private reason'])->assertOk();
        $mail = $this->sent();
        $this->assertSame([[$worker->email], ['office@equip-inc.com']], array_column($mail, 0));
        $this->assertStringContainsString('private reason', $mail[0][2]);
        $this->assertStringNotContainsString('private reason', $mail[1][2]);
        $this->assertStringContainsString('Leave request of Wan', $mail[1][2]);

        // Switched off: no email, but the bell still tells the supervisor.
        $bells = fn () => DB::table('user_notifications')->where('staff_id', $boss->id)->where('type', 'hr_request')->count();
        $n = $bells();
        $this->set('leave_request', false, 'approver', 'office@equip-inc.com');
        $this->leave($worker, 'medical', 4);
        $this->assertSame([], $this->sent());
        $this->assertSame($n + 1, $bells());
    }

    public function test_hr_admins_as_default_and_own_choice(): void
    {
        [$worker, $boss] = $this->team();
        $hr = $this->person('sales', ['name' => 'Hana']);
        Hr::syncPeople();
        DB::table('staff_access')->insert(['staff_id' => $hr->id, 'module' => 'hr_admin', 'level' => 'edit']);
        $this->set('leave_request', true, 'hr_admins');
        $this->sent();
        $this->leave($worker, 'medical', 2);
        $this->assertSame([[$hr->email]], array_column($this->sent(), 0));

        $this->set('leave_request', true, 'approver');
        $boss->forceFill(['notify_off' => 'hr_request'])->save();
        $this->leave($worker, 'medical', 3);
        $this->assertSame([], $this->sent());
    }

    public function test_events_email_only_when_switched_on(): void
    {
        $admin = $this->person('admin');
        $actor = $this->person('admin');
        $svc = $this->person('service');
        $this->sent();
        $send = function (string $type) use ($actor) {
            Notify::send($type, 'EB12 PM is completed by Ali', 'PM-1', 'http://localhost/x', $actor);
            EmailNotices::flush();

            return $this->sent();
        };
        foreach (array_diff(array_keys(Notify::TYPES), ['hr_request', 'hr_decision']) as $type) {
            $this->assertArrayHasKey($type, EmailNotices::KINDS);
            $this->assertSame([], $send($type), "$type starts off");
        }
        $this->set('report_completed', true, 'admins', 'client@example.com');
        $mail = $send('report_completed');
        $this->assertSame([[$admin->email, 'client@example.com']], array_column($mail, 0));
        $this->assertStringContainsString("EB12 PM is completed by Ali.\nPM-1", $mail[0][2]);
        $this->set('report_completed', true, 'service');
        $this->assertContains($svc->email, $send('report_completed')[0][0]);
        $this->set('report_completed', true, 'none', $actor->email);
        $this->assertSame([[$actor->email]], array_column($send('report_completed'), 0));
    }

    public function test_pma_list_once_a_day(): void
    {
        $admin = $this->person('admin');
        DB::table('app_settings')->where('name', 'notify_pma_last_run')->delete();
        Settings::flush();
        $this->set('invoice_daily', false, 'none');
        $this->set('pma_expiring', true, 'admins');
        DB::table('machines')->update(['pma_expiry' => null]);
        foreach ([1, 5, 30] as $days) {
            $m[] = Machine::forceCreate(['unit_id' => 'PX'.uniqid(), 'model' => 'GS', 'machine_type' => 'scissor_lift', 'ownership' => 'own_fleet', 'in_fleet' => true, 'pma_expiry' => today()->addDays($days)->toDateString()]);
        }
        $this->sent();
        $this->artisan('billing:daily')->assertSuccessful();
        $this->artisan('billing:daily')->assertSuccessful();
        $mail = $this->sent();
        $this->assertCount(1, $mail);
        $this->assertSame([$admin->email], $mail[0][0]);
        $this->assertSame('PMA expiring within 7 days: 2 machines', $mail[0][1]);
        $this->assertStringContainsString($m[0]->unit_id.': expires tomorrow', $mail[0][2]);
        $this->assertStringNotContainsString($m[2]->unit_id, $mail[0][2]);
    }
}
