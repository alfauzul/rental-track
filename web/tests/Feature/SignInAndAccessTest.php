<?php

namespace Tests\Feature;

use App\Mail\SignInLink;
use App\Models\Staff;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SignInAndAccessTest extends TestCase
{
    use DatabaseTransactions;

    private function person(string $role = 'sales', array $extra = []): Staff
    {
        return Staff::forceCreate(array_merge([
            'name' => 'Test '.ucfirst($role), 'email' => $role.uniqid().'@equip-inc.com', 'role' => $role, 'active' => true,
        ], $extra));
    }

    public function test_guests_are_sent_to_sign_in(): void
    {
        $this->get('/')->assertRedirect('/login');
        $this->get('/login')->assertOk()->assertSee('Email me a sign-in link');
    }

    public function test_unknown_or_inactive_email_gets_no_link(): void
    {
        Mail::fake();
        $off = $this->person('sales', ['active' => false]);
        $this->from('/login')->post('/login', ['email' => 'nobody@example.com'])->assertSessionHas('error');
        $this->from('/login')->post('/login', ['email' => $off->email])->assertSessionHas('error');
        Mail::assertNothingSent();
    }

    public function test_emailed_link_signs_in_once(): void
    {
        Mail::fake();
        $me = $this->person('sales');
        $this->from('/login')->post('/login', ['email' => strtoupper($me->email)])->assertSessionHas('sent');

        $url = null;
        Mail::assertSent(SignInLink::class, function (SignInLink $m) use ($me, &$url) {
            $url = $m->url;

            return $m->hasTo($me->email);
        });
        $path = parse_url($url, PHP_URL_PATH);
        $this->assertSame(1, DB::table('login_tokens')->where('staff_id', $me->id)->count());
        $this->assertSame(0, DB::table('login_tokens')->where('token_hash', basename($path))->count(), 'raw token must not be stored');

        $this->get($path)->assertOk()->assertSee('Continue to Rental Track');
        $this->post($path)->assertRedirect('/');
        $this->assertAuthenticatedAs($me);
        $this->assertNotNull($me->fresh()->last_login_at);

        auth()->logout();
        $this->post($path)->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_expired_link_is_refused(): void
    {
        $me = $this->person('sales');
        DB::table('login_tokens')->insert(['token_hash' => hash('sha256', 'old-token'), 'staff_id' => $me->id, 'expires_at' => now()->subMinute()]);
        $this->post('/login/old-token')->assertRedirect('/login');
        $this->assertGuest();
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
}
