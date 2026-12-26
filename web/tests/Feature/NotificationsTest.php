<?php

namespace Tests\Feature;

use App\Models\Machine;
use App\Models\Movement;
use App\Models\RentalJob;
use App\Models\Staff;
use App\Support\Notify;
use App\Support\WebPush;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NotificationsTest extends TestCase
{
    use DatabaseTransactions;

    private int $pushStatus = 201;

    protected function setUp(): void
    {
        parent::setUp();
        // Only the people made by each test.
        DB::table('staff')->update(['notify_enabled' => false]);
        Http::fake(fn () => Http::response('', $this->pushStatus));
    }

    private function person(string $role, array $extra = []): Staff
    {
        return Staff::forceCreate(array_merge(['name' => 'N '.$role.' '.uniqid(), 'email' => $role.uniqid().'@equip-inc.com', 'role' => $role,
            'active' => true, 'must_change_password' => false], $extra));
    }

    private function machine(array $extra = []): Machine
    {
        return Machine::forceCreate(array_merge(['unit_id' => 'NT-'.uniqid(), 'model' => 'GS-1930', 'machine_type' => 'scissor_lift',
            'ownership' => 'own_fleet', 'in_fleet' => true, 'current_hourmeter' => 100], $extra));
    }

    private function titles(Staff $s): array
    {
        return DB::table('user_notifications')->where('staff_id', $s->id)->orderBy('id')->pluck('title')->all();
    }

    private function subscribe(Staff $s): void
    {
        $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $ec = openssl_pkey_get_details($k)['ec'];
        $this->actingAs($s)->postJson('/notifications/devices', [
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/'.uniqid(),
            'keys' => ['p256dh' => WebPush::b64("\x04".str_pad($ec['x'], 32, "\0", STR_PAD_LEFT).str_pad($ec['y'], 32, "\0", STR_PAD_LEFT)), 'auth' => WebPush::b64(random_bytes(16))],
            'device' => 'Android · installed app',
        ])->assertOk();
    }

    public function test_sign_in_lasts_30_days(): void
    {
        $me = $this->person('sales', ['password' => 'Secret123']);
        $res = $this->post('/login', ['email' => $me->email, 'password' => 'Secret123'])->assertRedirect('/');
        $cookie = collect($res->headers->getCookies())->first(fn ($c) => str_starts_with($c->getName(), 'remember_web_'));
        $this->assertNotNull($cookie, 'stay-signed-in cookie set');
        $this->assertEqualsWithDelta(now()->addDays(30)->timestamp, $cookie->getExpiresTime(), 120);
        $this->assertNotNull($me->fresh()->remember_token);
        $this->assertSame(43200, config('session.lifetime'));
    }

    public function test_new_job_tells_others_with_rental_access_but_not_the_creator(): void
    {
        $sales = $this->person('sales');
        $acc = $this->person('accounts');
        $log = $this->person('logistics');
        $off = $this->person('service', ['notify_enabled' => false]);
        $noRental = $this->person('view_only', ['notify_off' => 'rental_new']);
        $this->subscribe($log);

        $m = $this->machine();
        $this->actingAs($sales)->post('/rental', ['client_name' => 'NOTIFY TEST SDN BHD', 'machine_id' => $m->id, 'status' => 'confirmed',
            'start_date' => today()->addDays(2)->toDateString(), 'end_date' => today()->addDays(32)->toDateString(),
            'rental_type' => 'monthly', 'rate' => '2800'])->assertRedirect();
        $job = RentalJob::latest('id')->first();

        $title = 'New rental job '.$job->number().' created by '.$sales->name;
        $this->assertSame([$title], $this->titles($acc));
        $this->assertSame([$title], $this->titles($log));
        $this->assertSame([], $this->titles($sales));
        $this->assertSame([], $this->titles($off));
        $this->assertSame([], $this->titles($noRental));
        // The phone alert went to logistics' device, after the page.
        Http::assertSent(fn (HttpRequest $r) => str_starts_with($r->url(), 'https://fcm.googleapis.com/fcm/send/')
            && $r->hasHeader('Content-Encoding', 'aes128gcm') && str_starts_with($r->header('Authorization')[0], 'vapid t='));

        // Bell list: count, open marks read and goes to the job.
        $this->actingAs($acc)->get('/')->assertOk()->assertSee('class="bell-count">1<', false);
        $n = DB::table('user_notifications')->where('staff_id', $acc->id)->first();
        $this->actingAs($acc)->get('/notifications')->assertOk()->assertSee($title)->assertSee('Mark all as read');
        $this->actingAs($acc)->get("/notifications/{$n->id}/open")->assertRedirect(route('rental.show', $job));
        $this->assertNotNull(DB::table('user_notifications')->where('id', $n->id)->value('read_at'));
        $this->actingAs($log)->get("/notifications/{$n->id}/open")->assertNotFound(); // someone else's
    }

    public function test_mob_demob_service_calls_and_accounts(): void
    {
        $sales = $this->person('sales');
        $log = $this->person('logistics');
        $svc = $this->person('service');
        $acc = $this->person('accounts');
        $admin = $this->person('admin');
        $m = $this->machine();
        $this->actingAs($sales)->post('/rental', ['client_name' => 'NOTIFY TEST SDN BHD', 'machine_id' => $m->id, 'status' => 'confirmed',
            'start_date' => today()->toDateString(), 'end_date' => today()->addDays(30)->toDateString(), 'rental_type' => 'monthly', 'rate' => '2800']);
        $job = RentalJob::latest('id')->first();
        DB::table('user_notifications')->delete();

        $mob = Movement::where('job_id', $job->id)->where('kind', 'mob')->first();
        $this->actingAs($log)->put("/moves/{$mob->id}", ['done_at' => now()->format('Y-m-d\TH:i'), 'hourmeter' => '120'])->assertRedirect();
        $this->assertContains($m->unit_id.' mobilized by '.$log->name, $this->titles($admin));
        $this->assertSame([], $this->titles($log));

        $this->actingAs($svc)->post('/service/calls', ['machine_id' => $m->id, 'reported_at' => now()->format('Y-m-d\TH:i'), 'issue' => 'Platform not lifting'])->assertRedirect();
        $call = \App\Models\ServiceCall::latest('id')->first();
        $this->assertContains('Service call '.$call->number().' for '.$m->unit_id.' created by '.$svc->name, $this->titles($admin));
        $this->actingAs($svc)->post("/service/calls/{$call->id}/close", ['closed_at' => now()->format('Y-m-d\TH:i'), 'service_remarks' => 'Fixed valve', 'chargeable' => '0'])->assertRedirect();
        $this->assertContains('Service call '.$call->number().' for '.$m->unit_id.' has been closed by '.$svc->name, $this->titles($admin));
        $this->assertContains('Service call '.$call->number().' for '.$m->unit_id.' has been closed by '.$svc->name, $this->titles($log), 'logistics can view Service');

        // Accounts kinds only reach people with Accounts access (logistics has none).
        $line = \App\Models\BillingLine::where('job_id', $job->id)->whereNull('deleted_at')->orderBy('id')->first();
        $this->actingAs($acc)->post("/accounts/{$line->id}/invoice", ['invoiced' => '1', 'invoice_no' => 'INV-N1', 'invoice_date' => today()->toDateString(), 'invoiced_amount' => '2800'])->assertRedirect();
        $this->assertContains('Invoice INV-N1 for '.$m->unit_id.' issued by '.$acc->name, $this->titles($admin));
        $this->assertContains('Invoice INV-N1 for '.$m->unit_id.' issued by '.$acc->name, $this->titles($sales));
        $this->assertNotContains('Invoice INV-N1 for '.$m->unit_id.' issued by '.$acc->name, $this->titles($log));
        $this->assertContains('Invoice INV-N1 for '.$m->unit_id.' issued by '.$acc->name, $this->titles($acc), 'accounts kinds also go to the person who did it');
        // Saving the same invoice again does not repeat it.
        $this->actingAs($acc)->post("/accounts/{$line->id}/invoice", ['invoiced' => '1', 'invoice_no' => 'INV-N1', 'invoice_date' => today()->toDateString(), 'invoiced_amount' => '2800']);
        $this->assertCount(1, array_filter($this->titles($admin), fn ($t) => str_starts_with($t, 'Invoice INV-N1')));

        $this->actingAs($acc)->post("/accounts/{$line->id}/payments", ['payment_date' => today()->toDateString(), 'amount' => '1000'])->assertRedirect();
        $this->assertContains('Payment RM 1,000.00 for '.$m->unit_id.' received by '.$acc->name, $this->titles($admin));
        $this->actingAs($acc)->post("/accounts/{$line->id}/cn", ['cn_no' => 'CN-N1', 'cn_date' => today()->toDateString(), 'cn_amount' => '100'])->assertRedirect();
        $this->assertContains('Credit note CN-N1 for '.$m->unit_id.' issued by '.$acc->name, $this->titles($admin));

        $this->actingAs($sales)->post('/back-charges', ['job' => $job->number(), 'amount' => '300', 'sales_remarks' => 'Damaged guard rail', 'issued' => '0'])->assertRedirect();
        $this->assertEmpty(array_filter($this->titles($admin), fn ($t) => str_starts_with($t, 'Backcharge')));
        $bc = \App\Models\BackCharge::latest('id')->first();
        $this->actingAs($acc)->put("/back-charges/{$bc->id}", ['amount' => '300', 'sales_remarks' => 'Damaged guard rail', 'issued' => '1', 'invoice_no' => 'BC-N1', 'invoice_date' => today()->toDateString()])->assertRedirect();
        $this->assertContains('Backcharge BC-N1 for '.$m->unit_id.' issued by '.$acc->name, $this->titles($admin));
        $this->assertContains('Payment RM 1,000.00 for '.$m->unit_id.' received by '.$acc->name, $this->titles($acc));
        $this->assertContains('Credit note CN-N1 for '.$m->unit_id.' issued by '.$acc->name, $this->titles($acc));
        $this->assertContains('Backcharge BC-N1 for '.$m->unit_id.' issued by '.$acc->name, $this->titles($acc));
        // Unless they switched the kind off for themselves.
        $acc->forceFill(['notify_off' => 'accounts'])->save();
        $this->actingAs($acc->fresh())->post("/accounts/{$line->id}/payments", ['payment_date' => today()->toDateString(), 'amount' => '500'])->assertRedirect();
        $this->assertNotContains('Payment RM 500.00 for '.$m->unit_id.' received by '.$acc->name, $this->titles($acc));
        $this->assertContains('Payment RM 500.00 for '.$m->unit_id.' received by '.$acc->name, $this->titles($admin));
    }

    public function test_pma_countdown_once_a_day_and_renewal(): void
    {
        $admin = $this->person('admin');
        $svc = $this->person('service');
        $m = $this->machine(['pma_expiry' => today()->addDays(3)->toDateString(), 'pma_no' => 'PMA-9']);
        $far = $this->machine(['pma_expiry' => today()->addDays(30)->toDateString()]);
        DB::table('app_settings')->where('name', 'notify_pma_last_run')->delete();

        $this->artisan('billing:daily --no-email')->assertSuccessful();
        $this->artisan('billing:daily --no-email')->assertSuccessful(); // twice the same day: no repeat
        $this->assertSame([$m->unit_id.': PMA is expiring in 3 days'], $this->titles($svc));
        $this->assertNotContains($far->unit_id.': PMA is expiring in 30 days', $this->titles($svc));

        // Next day the countdown replaces yesterday's entry.
        $this->travel(1)->days();
        $this->artisan('billing:daily --no-email')->assertSuccessful();
        $this->assertSame([$m->unit_id.': PMA is expiring in 2 days'], $this->titles($svc));
        $this->travelBack();

        // Renewed in the fleet page: everyone else told, countdown gone.
        $this->actingAs($admin)->put("/fleet/{$m->id}", ['unit_id' => $m->unit_id, 'machine_type' => 'scissor_lift', 'ownership' => 'own_fleet', 'active' => '1',
            'pma_no' => 'PMA-9', 'pma_expiry' => today()->addYear()->toDateString()])->assertRedirect();
        $this->assertSame(['PMA for '.$m->unit_id.' renewed'], $this->titles($svc));
        $this->assertSame([], $this->titles($admin));
    }

    public function test_settings_choices_devices_and_test(): void
    {
        $log = $this->person('logistics');
        $this->actingAs($log)->get('/notifications/settings')->assertOk()
            ->assertSee('Machine mobilized')->assertSee('Service call created')->assertSee('New rental job created')
            ->assertDontSee('Invoice, credit note', false) // no Accounts access
            ->assertSee('data-vapid="'.WebPush::publicKey().'"', false);
        $this->assertSame(65, strlen(WebPush::unb64(WebPush::publicKey())));

        // Untick everything but MOB: the rest is off; master switch off.
        $this->actingAs($log)->post('/notifications/settings', ['enabled' => '1', 'types' => ['mob_done']])->assertRedirect('/notifications/settings');
        $log->refresh();
        $this->assertTrue(Notify::wants($log, 'mob_done'));
        $this->assertFalse(Notify::wants($log, 'demob_done'));
        $this->assertFalse(Notify::wants($log, 'accounts'));
        $this->actingAs($log)->post('/notifications/settings', ['types' => ['mob_done']]);
        $this->assertFalse($log->fresh()->notify_enabled);
        $this->assertFalse(Notify::wants($log->fresh(), 'mob_done'));

        // Device: added once (same endpoint updates), listed, test goes to it, removed.
        $this->subscribe($log);
        $this->assertSame(1, DB::table('push_subscriptions')->where('staff_id', $log->id)->count());
        $this->actingAs($log)->get('/notifications/settings')->assertSee('Android · installed app');
        $this->actingAs($log)->postJson('/notifications/test')->assertOk()->assertJson(['sent' => 1]);
        $this->actingAs($log)->postJson('/notifications/devices', ['endpoint' => 'https://x.example/1', 'keys' => ['p256dh' => 'bad', 'auth' => 'bad']])->assertStatus(422);
        $id = DB::table('push_subscriptions')->where('staff_id', $log->id)->value('id');
        $this->actingAs($log)->post('/notifications/devices/remove', ['id' => $id])->assertRedirect();
        $this->assertSame(0, DB::table('push_subscriptions')->where('staff_id', $log->id)->count());

        // A phone that uninstalled the app (410) is dropped when an alert fails.
        $this->subscribe($log);
        $this->pushStatus = 410;
        $this->actingAs($log)->postJson('/notifications/test')->assertJson(['sent' => 0]);
        $this->assertSame(0, DB::table('push_subscriptions')->where('staff_id', $log->id)->count());
    }

    public function test_install_files_and_pages(): void
    {
        $me = $this->person('sales');
        $this->actingAs($me)->get('/')->assertOk()->assertSee('data-install-box', false)->assertSee('sw.js', false);
        $this->actingAs($me)->get('/profile')->assertOk()->assertSee('Install Rental Track')->assertSee('Notifications');
        $this->actingAs($me)->get('/notifications')->assertOk()->assertSee('No notifications yet');
        $this->assertFileExists(public_path('sw.js'));
        $this->assertFileExists(public_path('img/rt-badge.png'));
        $manifest = json_decode(file_get_contents(public_path('manifest.webmanifest')), true);
        $this->assertSame('standalone', $manifest['display']);
    }
}
