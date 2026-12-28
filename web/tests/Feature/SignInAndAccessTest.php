<?php

namespace Tests\Feature;

use App\Models\Staff;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class SignInAndAccessTest extends TestCase
{
    use DatabaseTransactions;

    private function person(string $role = 'sales', array $extra = []): Staff
    {
        return Staff::forceCreate(array_merge([
            'name' => 'Test '.ucfirst($role), 'email' => $role.uniqid().'@equip-inc.com', 'role' => $role, 'active' => true,
            'must_change_password' => false,
        ], $extra));
    }

    /** The staff form, as Settings > Staff sends it. */
    private function staffForm(Staff $by, array $data, string $action = 'user_save')
    {
        return $this->actingAs($by)->postJson(route('hr.api', $action), $data);
    }

    private function account(Staff $p, array $more = []): array
    {
        return $more + ['id' => $p->id, 'name' => $p->name, 'email' => $p->email, 'active' => 1, 'app_role' => $p->role, 'access' => 'default'];
    }

    public function test_guests_are_sent_to_sign_in(): void
    {
        $this->get('/')->assertRedirect('/login');
        $this->get('/login')->assertOk()->assertSee('Password');
    }

    public function test_right_password_signs_in(): void
    {
        $me = $this->person('sales', ['password' => 'Secret123', 'must_change_password' => false]);
        $this->post('/login', ['email' => strtoupper($me->email), 'password' => 'Secret123'])->assertRedirect('/');
        $this->assertAuthenticatedAs($me);
        $this->assertNotNull($me->fresh()->last_login_at);
        $this->assertTrue(str_starts_with($me->fresh()->password, '$2y$'), 'stored as bcrypt hash');
    }

    public function test_wrong_password_inactive_or_no_password_is_refused(): void
    {
        $me = $this->person('sales', ['password' => 'Secret123', 'must_change_password' => false]);
        $off = $this->person('sales', ['password' => 'Secret123', 'active' => false]);
        $none = $this->person('sales');
        $this->from('/login')->post('/login', ['email' => $me->email, 'password' => 'wrong1234'])->assertSessionHas('error');
        $this->from('/login')->post('/login', ['email' => $off->email, 'password' => 'Secret123'])->assertSessionHas('error');
        $this->from('/login')->post('/login', ['email' => $none->email, 'password' => ''])->assertSessionHasErrors('password');
        $this->assertGuest();
    }

    public function test_five_wrong_tries_lock_the_email_for_a_minute(): void
    {
        $me = $this->person('sales', ['password' => 'Secret123', 'must_change_password' => false]);
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => $me->email, 'password' => 'wrong'.$i]);
        }
        $this->from('/login')->post('/login', ['email' => $me->email, 'password' => 'Secret123'])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'Too many tries'));
        $this->assertGuest();
    }

    public function test_temporary_password_must_be_changed_first(): void
    {
        $me = $this->person('sales', ['password' => 'Temp12345', 'must_change_password' => true]);
        $this->post('/login', ['email' => $me->email, 'password' => 'Temp12345'])->assertRedirect('/password');
        $this->get('/')->assertRedirect('/password');
        $this->get('/password')->assertOk()->assertSee('Choose your password');

        $this->from('/password')->post('/password', ['current_password' => 'Temp12345', 'password' => 'short', 'password_confirmation' => 'short'])
            ->assertSessionHasErrors('password');
        $this->from('/password')->post('/password', ['current_password' => 'nope', 'password' => 'NewPass123', 'password_confirmation' => 'NewPass123'])
            ->assertSessionHasErrors('current_password');
        $this->post('/password', ['current_password' => 'Temp12345', 'password' => 'NewPass123', 'password_confirmation' => 'NewPass123'])
            ->assertRedirect('/');
        $this->assertFalse($me->fresh()->must_change_password);
        $this->get('/')->assertOk();

        auth()->logout();
        $this->post('/login', ['email' => $me->email, 'password' => 'NewPass123'])->assertRedirect('/');
    }

    public function test_admin_resets_a_password_and_sees_it_once(): void
    {
        $admin = $this->person('admin', ['password' => 'Admin1234', 'must_change_password' => false]);
        $p = $this->person('sales', ['password' => 'Old12345', 'must_change_password' => false]);
        $temp = $this->staffForm($admin, ['id' => $p->id], 'user_password')->assertOk()->json('password');
        $this->assertSame(10, strlen($temp));
        $p->refresh();
        $this->assertTrue($p->must_change_password);
        $this->assertTrue(Hash::check($temp, $p->password));
        $row = collect($this->getJson(route('hr.api', 'accounts_list'))->assertOk()->json())->firstWhere('id', $p->id);
        $this->assertSame([true, true], [$row['has_password'], $row['temp_password']]);
        $this->assertStringNotContainsString($temp, (string) DB::table('hr_audit_log')->orderByDesc('id')->value('detail'));

        $this->staffForm($admin, ['id' => $admin->id], 'user_password')->assertStatus(422);
        $this->staffForm($this->person('sales'), ['id' => $p->id], 'user_password')->assertForbidden();
    }

    public function test_first_sign_in_by_forgot_password_link(): void
    {
        Notification::fake();
        $me = $this->person('sales'); // on the staff list, no password yet
        $this->get('/login')->assertSee('Forgot your password?');
        $this->get('/forgot-password')->assertOk();

        $this->from('/forgot-password')->post('/forgot-password', ['email' => strtoupper($me->email)])
            ->assertRedirect('/forgot-password')->assertSessionHas('status');

        $token = null;
        Notification::assertSentTo($me, ResetPassword::class, function (ResetPassword $n) use (&$token, $me) {
            $token = $n->token;
            $mail = $n->toMail($me);
            $this->assertSame('Set your Rental Track password', $mail->subject);
            $this->assertStringContainsString('/reset-password/'.$token, $mail->actionUrl);

            return true;
        });
        $this->assertNotSame($token, DB::table('password_reset_tokens')->where('email', $me->email)->value('token'), 'token stored hashed');

        $this->get('/reset-password/'.$token.'?email='.urlencode($me->email))->assertOk()->assertSee('Set your password');
        $this->from('/reset-password/'.$token)->post('/reset-password', ['token' => $token, 'email' => $me->email, 'password' => 'abc', 'password_confirmation' => 'abc'])
            ->assertSessionHasErrors('password');
        $this->post('/reset-password', ['token' => $token, 'email' => $me->email, 'password' => 'MyPass2026', 'password_confirmation' => 'MyPass2026'])
            ->assertRedirect('/login')->assertSessionHas('status');

        // The link works once.
        $this->from('/reset-password/'.$token)->post('/reset-password', ['token' => $token, 'email' => $me->email, 'password' => 'Other2026x', 'password_confirmation' => 'Other2026x'])
            ->assertSessionHas('error');

        $this->post('/login', ['email' => $me->email, 'password' => 'MyPass2026'])->assertRedirect('/');
        $this->assertAuthenticatedAs($me);
    }

    public function test_forgot_password_sends_nothing_to_unknown_or_inactive_emails_and_says_the_same(): void
    {
        Notification::fake();
        $off = $this->person('sales', ['active' => false]);
        $this->from('/forgot-password')->post('/forgot-password', ['email' => 'stranger@example.com'])->assertSessionHas('status');
        $this->from('/forgot-password')->post('/forgot-password', ['email' => $off->email])->assertSessionHas('status');
        Notification::assertNothingSent();
    }

    public function test_mail_server_failure_shows_a_message_not_an_error_page(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.scheme' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);
        $me = $this->person('sales');
        $this->from('/forgot-password')->post('/forgot-password', ['email' => $me->email])
            ->assertRedirect('/forgot-password')->assertSessionHas('error', fn ($m) => str_contains($m, 'could not be sent'));
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', $me->email)->count());
    }

    public function test_bad_reset_token_is_refused(): void
    {
        $me = $this->person('sales', ['password' => 'Keep12345']);
        $this->from('/reset-password/x')->post('/reset-password', ['token' => 'made-up', 'email' => $me->email, 'password' => 'NewPass123', 'password_confirmation' => 'NewPass123'])
            ->assertSessionHas('error');
        $this->post('/login', ['email' => $me->email, 'password' => 'Keep12345'])->assertRedirect('/');
    }

    public function test_home_shows_fleet_and_today(): void
    {
        $this->actingAs($this->person('accounts'))->get('/')
            ->assertOk()->assertSee('Own fleet')->assertSee('Invoices due today')->assertSee('Mobs today');
    }

    public function test_invoices_due_hidden_without_accounts_access(): void
    {
        $this->actingAs($this->person('logistics'))->get('/')->assertOk()->assertDontSee('Invoices due today');
    }

    public function test_only_admins_manage_accounts_and_nobody_sees_levels_on_the_profile(): void
    {
        $sales = $this->person('sales');
        foreach (['/team', '/settings/staff', '/settings/access'] as $url) {
            $this->actingAs($sales)->get($url)->assertForbidden();
        }
        $this->getJson(route('hr.api', 'accounts_list'))->assertForbidden();
        $this->staffForm($sales, $this->account($sales, ['app_role' => 'admin']))->assertForbidden();
        foreach ([$sales, $this->person('admin')] as $p) {
            $this->actingAs($p)->get('/profile')->assertOk()->assertSee('Change password')->assertDontSee('Access level</h2>', false)->assertDontSee('MOB and DEMOB');
        }
    }

    public function test_old_team_access_links_open_the_staff_list(): void
    {
        $admin = $this->person('admin');
        foreach (['/team', '/team/new', "/team/{$admin->id}", "/team/{$admin->id}/edit"] as $url) {
            $this->actingAs($admin)->get($url)->assertRedirect('/settings/staff');
        }
        $this->get('/settings/access')->assertSee(route('settings.staff'));
        $this->get('/settings/staff')->assertOk()->assertSee('data-page="staff"', false);

        // With HR Admin Edit the list is in HR Admin, with the HR details.
        $hr = $this->person('admin');
        DB::table('staff_access')->insert(['staff_id' => $hr->id, 'module' => 'hr_admin', 'level' => 'edit']);
        $this->actingAs($hr)->get('/team')->assertRedirect('/hr/admin');
        $this->get('/settings/staff')->assertRedirect('/hr/admin');
    }

    public function test_an_admin_outside_hr_can_still_manage_accounts(): void
    {
        $admin = $this->person('admin');
        \App\Hr\Hr::syncPeople();
        DB::table('hr_profiles')->where('staff_id', $admin->id)->update(['in_hr' => false]);
        $p = $this->person('sales');
        $list = $this->actingAs($admin)->getJson(route('hr.api', 'accounts_list'))->assertOk()->json();
        $row = collect($list)->firstWhere('id', $p->id);
        $this->assertSame('sales', $row['app_role']);
        $this->assertSame([], array_intersect(['join_date', 'emp_no', 'work_type', 'supervisor'], array_keys($row)));
        $join = DB::table('hr_profiles')->where('staff_id', $p->id)->update(['join_date' => '2020-01-01', 'emp_no' => 'E1']);
        $this->staffForm($admin, $this->account($p, ['phone' => '019', 'join_date' => '1999-01-01', 'in_hr' => 0]))->assertOk();
        $this->assertSame('019', $p->fresh()->phone);
        $hr = DB::table('hr_profiles')->where('staff_id', $p->id)->first();
        $this->assertSame(['2020-01-01', 'E1', 1], [$hr->join_date, $hr->emp_no, (int) $hr->in_hr]); // HR details are not theirs to change
        $this->getJson(route('hr.api', 'users_list'))->assertForbidden();
    }

    public function test_admin_saves_role_and_only_differences_from_defaults(): void
    {
        $admin = $this->person('admin');
        $p = $this->person('sales');
        $levels = ['rental' => 'view', 'move' => 'edit', 'service' => 'view', 'accounts' => 'none',
            'back_charge' => 'none', 'master' => 'view', 'reports' => 'none'];

        $this->staffForm($admin, $this->account($p, ['app_role' => 'logistics', 'access' => 'custom', 'm' => $levels]))->assertOk();

        $p->refresh();
        $this->assertSame('logistics', $p->role);
        // These levels equal the logistics defaults, so no overrides are stored.
        $this->assertSame([], DB::table('staff_access')->where('staff_id', $p->id)->pluck('level', 'module')->all());

        $levels['accounts'] = 'view';
        $this->staffForm($admin, $this->account($p, ['app_role' => 'logistics', 'access' => 'custom', 'm' => $levels]))->assertOk();
        $this->assertSame(['accounts' => 'view'], DB::table('staff_access')->where('staff_id', $p->id)->pluck('level', 'module')->all());
        $this->assertSame('view', $p->access()['accounts']);
    }

    public function test_admin_cannot_drop_own_admin_role(): void
    {
        $admin = $this->person('admin');
        $this->staffForm($admin, $this->account($admin, ['app_role' => 'sales']))->assertStatus(422);
        $this->assertSame('admin', $admin->fresh()->role);
    }

    public function test_bad_role_or_level_is_rejected(): void
    {
        $admin = $this->person('admin');
        $p = $this->person('sales');
        $this->staffForm($admin, $this->account($p, ['app_role' => 'boss']))->assertStatus(422);
        $this->staffForm($admin, $this->account($p, ['access' => 'custom', 'm' => ['rental' => 'god'] + $p->access()]))->assertStatus(422);
    }

    public function test_every_screen_renders(): void
    {
        $admin = $this->person('admin');
        foreach (['/', '/services', '/profile', '/settings/staff', '/rental', '/mob', '/demob', '/service', '/soon'] as $url) {
            $this->actingAs($admin)->get($url)->assertOk();
        }
    }

    public function test_admin_adds_edits_and_removes_people(): void
    {
        $admin = $this->person('admin');
        $new = ['id' => 0, 'name' => 'New Tech', 'email' => ' New.Tech@Equip-Inc.com ', 'app_role' => 'service', 'access' => 'default', 'active' => 1];
        $id = $this->staffForm($admin, $new)->assertOk()->json('id');
        $p = Staff::findOrFail($id);
        $this->assertSame(['new.tech@equip-inc.com', 'service', true], [$p->email, $p->role, $p->active]);
        $this->staffForm($admin, ['name' => 'Dup'] + $new)->assertStatus(422);
        $this->staffForm($admin, $this->account($p, ['name' => 'New Tech 2', 'phone' => '012']))->assertOk();
        $this->assertSame('New Tech 2', $p->fresh()->name);

        $this->staffForm($this->person('sales'), $new)->assertForbidden();
        $this->staffForm($this->person('sales'), ['id' => $p->id], 'user_remove')->assertForbidden();
        $this->staffForm($admin, ['id' => $p->id], 'user_remove')->assertOk();
        $this->assertNull(Staff::find($p->id));
        $this->staffForm($admin, ['id' => $admin->id], 'user_remove')->assertStatus(409);
        $this->assertNotNull($admin->fresh());
    }

    public function test_inactive_person_is_signed_out_and_cannot_sign_in(): void
    {
        $admin = $this->person('admin');
        $p = $this->person('sales', ['password' => 'Secret123']);
        $this->staffForm($admin, $this->account($p, ['active' => 0]))->assertOk();
        $this->assertFalse($p->fresh()->active);

        $this->actingAs($p->fresh())->get('/')->assertRedirect('/login');
        $this->assertGuest();
        $this->from('/login')->post('/login', ['email' => $p->email, 'password' => 'Secret123'])->assertSessionHas('error');
        $this->assertGuest();

        $this->staffForm($admin, $this->account($admin, ['active' => 0]))->assertStatus(422);
        $this->assertTrue($admin->fresh()->active);
    }

    /** The back arrow follows the pages the person opened (public/js/back.js, update-125); it knows them by the "Back" label. */
    public function test_pages_carry_the_back_arrow_script(): void
    {
        $this->get('/login')->assertOk()->assertDontSee('js/back.js');
        $me = Staff::forceCreate(['name' => 'B', 'email' => 'b'.uniqid().'@equip-inc.com', 'role' => 'admin', 'active' => true, 'must_change_password' => false]);
        $this->actingAs($me)->get('/profile')->assertOk()->assertSee('js/back.js', false)
            ->assertSee('data-uid="'.$me->id.'"', false)->assertSee('aria-label="Back"', false);
    }
}
