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
        $this->actingAs($admin)->from("/team/{$p->id}")->post("/team/{$p->id}/password")->assertRedirect("/team/{$p->id}");
        $temp = session('temporary_password');
        $this->assertSame(10, strlen($temp));
        $p->refresh();
        $this->assertTrue($p->must_change_password);
        $this->assertTrue(Hash::check($temp, $p->password));
        $this->actingAs($admin)->get("/team/{$p->id}")->assertSee('Reset to a temporary password');

        $this->actingAs($admin)->from("/team/{$admin->id}")->post("/team/{$admin->id}/password")->assertSessionHas('error');
        $sales = $this->person('sales', ['must_change_password' => false]);
        $this->actingAs($sales)->post("/team/{$p->id}/password")->assertForbidden();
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

    public function test_only_admins_manage_team_access(): void
    {
        $sales = $this->person('sales');
        $this->actingAs($sales)->get('/team')->assertForbidden();
        $this->actingAs($sales)->post("/team/{$sales->id}/access", ['role' => 'admin'])->assertForbidden();
        $this->actingAs($sales)->get('/profile')->assertOk()->assertSee('Only admins can change this.');
    }

    public function test_admin_saves_role_and_only_differences_from_defaults(): void
    {
        $admin = $this->person('admin');
        $p = $this->person('sales');
        $levels = ['rental' => 'view', 'move' => 'edit', 'service' => 'view', 'accounts' => 'none',
            'back_charge' => 'none', 'master' => 'view', 'reports' => 'none'];

        $this->actingAs($admin)->from("/team/{$p->id}")
            ->post("/team/{$p->id}/access", ['role' => 'logistics', 'm' => $levels])
            ->assertRedirect("/team/{$p->id}")->assertSessionHas('saved');

        $p->refresh();
        $this->assertSame('logistics', $p->role);
        // These levels equal the logistics defaults, so no overrides are stored.
        $this->assertSame([], DB::table('staff_access')->where('staff_id', $p->id)->pluck('level', 'module')->all());

        $levels['accounts'] = 'view';
        $this->actingAs($admin)->post("/team/{$p->id}/access", ['role' => 'logistics', 'm' => $levels]);
        $this->assertSame(['accounts' => 'view'], DB::table('staff_access')->where('staff_id', $p->id)->pluck('level', 'module')->all());
        $this->assertSame('view', $p->access()['accounts']);
    }

    public function test_admin_cannot_drop_own_admin_role(): void
    {
        $admin = $this->person('admin');
        $this->actingAs($admin)->from('/profile')->post("/team/{$admin->id}/access", ['role' => 'sales'])->assertSessionHas('error');
        $this->assertSame('admin', $admin->fresh()->role);
    }

    public function test_bad_role_or_level_is_rejected(): void
    {
        $admin = $this->person('admin');
        $p = $this->person('sales');
        $this->actingAs($admin)->post("/team/{$p->id}/access", ['role' => 'boss'])->assertSessionHasErrors('role');
        $this->actingAs($admin)->post("/team/{$p->id}/access", ['role' => 'sales', 'm' => ['rental' => 'god']])->assertSessionHasErrors('m.rental');
    }

    public function test_every_screen_renders(): void
    {
        $admin = $this->person('admin');
        foreach (['/', '/services', '/profile', '/team', "/team/{$admin->id}", '/rental', '/mob', '/demob', '/service', '/soon'] as $url) {
            $this->actingAs($admin)->get($url)->assertOk();
        }
    }

    public function test_admin_adds_edits_and_removes_people(): void
    {
        $admin = $this->person('admin');
        $this->actingAs($admin)->get('/team/new')->assertOk()->assertSee('Add person');
        $this->actingAs($admin)->post('/team', ['name' => 'New Tech', 'email' => ' New.Tech@Equip-Inc.com ', 'role' => 'service', 'active' => '1'])
            ->assertRedirect();
        $p = Staff::where('email', 'new.tech@equip-inc.com')->firstOrFail();
        $this->assertSame('service', $p->role);
        $this->assertTrue($p->active);
        $this->actingAs($admin)->from('/team/new')->post('/team', ['name' => 'Dup', 'email' => 'new.tech@equip-inc.com', 'role' => 'sales'])
            ->assertSessionHasErrors('email');

        $this->actingAs($admin)->put("/team/{$p->id}", ['name' => 'New Tech 2', 'email' => 'new.tech@equip-inc.com', 'phone' => '012', 'active' => '1'])
            ->assertRedirect("/team/{$p->id}");
        $this->assertSame('New Tech 2', $p->fresh()->name);
        $this->actingAs($admin)->put("/team/{$p->id}", ['name' => 'New Tech 2', 'email' => 'new.tech@equip-inc.com', 'supervisor' => $admin->name, 'active' => '1']);
        $this->assertSame($admin->name, $p->fresh()->supervisor);
        $this->actingAs($admin)->from("/team/{$p->id}/edit")->put("/team/{$p->id}", ['name' => 'New Tech 2', 'email' => 'new.tech@equip-inc.com', 'supervisor' => 'Nobody Here', 'active' => '1'])
            ->assertSessionHasErrors('supervisor');
        $this->actingAs($admin)->get("/team/{$p->id}/edit")->assertSee('<option value="'.e($admin->name).'"', false);

        $this->actingAs($admin)->delete("/team/{$p->id}")->assertRedirect('/team');
        $this->assertNull(Staff::find($p->id));
        $this->actingAs($admin)->from("/team/{$admin->id}")->delete("/team/{$admin->id}")->assertSessionHas('error');
        $this->assertNotNull($admin->fresh());

        $sales = $this->person('sales');
        $this->actingAs($sales)->post('/team', ['name' => 'X', 'email' => 'x@equip-inc.com', 'role' => 'admin'])->assertForbidden();
        $this->actingAs($sales)->delete("/team/{$admin->id}")->assertForbidden();
    }

    public function test_inactive_person_is_signed_out_and_cannot_sign_in(): void
    {
        $admin = $this->person('admin');
        $p = $this->person('sales', ['password' => 'Secret123']);
        $this->actingAs($admin)->put("/team/{$p->id}", ['name' => $p->name, 'email' => $p->email]) // Active unticked
            ->assertSessionHas('status');
        $this->assertFalse($p->fresh()->active);
        $this->actingAs($admin)->get('/team?show=inactive')->assertSee($p->name);

        $this->actingAs($p->fresh())->get('/')->assertRedirect('/login');
        $this->assertGuest();
        $this->from('/login')->post('/login', ['email' => $p->email, 'password' => 'Secret123'])->assertSessionHas('error');
        $this->assertGuest();

        $this->actingAs($admin)->from("/team/{$admin->id}/edit")->put("/team/{$admin->id}", ['name' => $admin->name, 'email' => $admin->email])
            ->assertSessionHas('error');
        $this->assertTrue($admin->fresh()->active);
    }
}
