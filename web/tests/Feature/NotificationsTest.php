<?php

namespace Tests\Feature;

use App\Models\BackCharge;
use App\Models\BillingLine;
use App\Models\Machine;
use App\Models\Movement;
use App\Models\Payment;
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

    public function test_accounts_notifications_only_with_accounts_access(): void
    {
        $acc = $this->person('accounts');
        $svc = $this->person('service');
        $set = function (string $level) use ($svc) {
            DB::table('staff_access')->updateOrInsert(['staff_id' => $svc->id, 'module' => 'accounts'], ['level' => $level]);
        };
        $send = fn (string $title) => Notify::send('accounts', $title, 'RM 100.00', route('home'), $acc);

        $send('Invoice A1');
        $this->assertSame([], $this->titles($svc));
        // View is enough, for the list and for the settings page.
        $set('view');
        $send('Invoice A2');
        Notify::accountsDeleted('Backcharge', new \App\Models\BackCharge(['machine_unit_id' => 'X1']), null, 50, route('home'), $acc);
        Notify::send('service_call_new', 'Service call S1', null, route('home'), $acc);
        $this->actingAs($svc)->get('/notifications')->assertSee('Invoice A2')->assertSee('Backcharge for X1')->assertSee('Service call S1');
        $this->assertSame(3, Notify::listFor($svc)->count());

        // Access taken away: old ones leave the list, the bell count, the app badge and the link.
        $set('none');
        $id = DB::table('user_notifications')->where('staff_id', $svc->id)->where('title', 'Invoice A2')->value('id');
        $this->actingAs($svc)->get('/notifications')->assertDontSee('Invoice A2')->assertDontSee('Backcharge for X1')->assertSee('Service call S1')
            ->assertSee('data-unread="1"', false);
        $this->get("/notifications/$id/open")->assertNotFound();
        $this->get('/notifications/settings')->assertDontSee('Invoice, credit note', false);
        $this->post('/notifications/read-all');
        $this->assertNull(DB::table('user_notifications')->where('id', $id)->value('read_at'));

        // Given back: they are there again.
        $set('edit');
        $this->get('/notifications')->assertSee('Invoice A2');
    }

    public function test_a_shared_device_follows_the_person_signed_in(): void
    {
        $acc = $this->person('accounts');
        $svc = $this->person('service');
        $this->subscribe($acc);
        $row = DB::table('push_subscriptions')->where('staff_id', $acc->id)->first();
        // What the page sends after someone else signs in on the same browser: no device name.
        $this->actingAs($svc)->postJson('/notifications/devices', ['endpoint' => $row->endpoint, 'keys' => ['p256dh' => $row->p256dh, 'auth' => $row->auth]])->assertOk();
        $now = DB::table('push_subscriptions')->where('endpoint_hash', $row->endpoint_hash)->get();
        $this->assertCount(1, $now);
        $this->assertSame([$svc->id, $row->device], [(int) $now[0]->staff_id, $now[0]->device]);
        Http::assertNothingSent();
        Notify::send('accounts', 'Invoice A3', null, route('home'));
        Notify::flush();
        Http::assertNothingSent();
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

    /** zul 28 Dec (update-107): everyone sees when an invoice entry or a rental job is deleted, and by whom. */
    public function test_deleting_invoices_and_jobs_is_told(): void
    {
        [$sales, $acc, $log] = [$this->person('sales'), $this->person('accounts'), $this->person('logistics')];
        $input = fn (Machine $m, int $from) => ['client_name' => 'NOTIFY TEST SDN BHD', 'machine_id' => $m->id, 'status' => 'confirmed',
            'start_date' => today()->addDays($from)->toDateString(), 'end_date' => today()->addDays($from + 2)->toDateString(), 'rental_type' => 'daily', 'rate' => '240'];
        $all = fn (Staff $s) => DB::table('user_notifications')->where('staff_id', $s->id)->orderBy('id')->get();
        $clear = fn () => DB::table('user_notifications')->delete();

        // An entry in To invoice: people with Accounts access are told, the person who did it too, logistics not.
        $m = $this->machine();
        $this->actingAs($sales)->post('/rental', $input($m, 0))->assertRedirect();
        $job = RentalJob::latest('id')->first();
        $line = BillingLine::where('job_id', $job->id)->firstOrFail();
        $clear();
        $this->actingAs($acc)->delete("/accounts/{$line->id}")->assertRedirect();
        foreach ([$sales, $acc] as $s) {
            $n = $all($s)->sole();
            $this->assertSame('To invoice entry for '.$m->unit_id.' deleted by '.$acc->name, $n->title);
            $this->assertSame($job->number().' · NOTIFY TEST SDN BHD · RM 720.00 · due '.today()->format('j M Y'), $n->body);
            $this->actingAs($s)->get("/notifications/{$n->id}/open")->assertRedirect(route('rental.show', $job));
        }
        $this->assertSame([], $this->titles($log));

        // Payment, credit note and backcharge.
        $inv = BillingLine::create(['job_id' => $job->id, 'machine_unit_id' => $m->unit_id, 'client_name' => 'NOTIFY TEST SDN BHD', 'due_date' => today(), 'manual' => true,
            'amount_to_invoice' => 500, 'invoiced' => true, 'invoice_no' => 'TIV-107', 'invoiced_amount' => 500, 'invoice_date' => today(), 'cn_issued' => true, 'cn_no' => 'CN-107', 'cn_date' => today(), 'cn_amount' => 50]);
        $pay = Payment::create(['line_id' => $inv->id, 'payment_date' => today(), 'amount' => 100, 'created_by' => 'x', 'created_at' => now()]);
        $bc = BackCharge::create(['job_id' => $job->id, 'machine_unit_id' => $m->unit_id, 'client_name' => 'NOTIFY TEST SDN BHD', 'amount' => 80, 'issued' => false, 'created_at' => now()]);
        $clear();
        $this->actingAs($acc)->delete("/accounts/{$inv->id}/payments/{$pay->id}")->assertRedirect();
        $this->actingAs($acc)->post("/accounts/{$inv->id}/clear/cn")->assertRedirect();
        $this->actingAs($acc)->post("/accounts/{$inv->id}/clear/cn")->assertRedirect(); // nothing left to clear
        $this->actingAs($this->person('admin', ['notify_enabled' => false]))->delete("/back-charges/{$bc->id}")->assertRedirect();
        $got = $all($acc);
        $this->assertCount(3, $got);
        $this->assertStringStartsWith('Payment for '.$m->unit_id.' deleted by ', $got[0]->title);
        $this->assertStringEndsWith('RM 100.00 · Invoice TIV-107', $got[0]->body);
        $this->assertStringStartsWith('Credit note CN-107 for ', $got[1]->title);
        $this->assertStringStartsWith('Backcharge for ', $got[2]->title);
        // An issued invoice, with its number.
        $clear();
        $this->actingAs($acc)->delete("/accounts/{$inv->id}")->assertSessionHas('status');
        $n = $all($acc)->sole();
        $this->assertSame('Issued invoice TIV-107 for '.$m->unit_id.' deleted by '.$acc->name, $n->title);
        $this->assertSame($job->number().' · NOTIFY TEST SDN BHD · RM 500.00 · dated '.today()->format('j M Y'), $n->body);

        // A job: everyone with Rental access, the sales PIC who deleted it included.
        $m2 = $this->machine();
        $this->actingAs($sales)->post('/rental', $input($m2, 5));
        $job2 = RentalJob::latest('id')->first();
        $clear();
        $this->actingAs($log)->delete("/rental/{$job2->id}"); // not its sales PIC: refused
        $this->assertSame([], $this->titles($acc));
        $this->actingAs($sales)->delete("/rental/{$job2->id}")->assertRedirect('/rental?tab=upcoming');
        foreach ([$sales, $acc, $log] as $s) {
            $this->assertSame(['Rental job '.$job2->number().' deleted by '.$sales->name], $this->titles($s));
        }
        $this->assertStringStartsWith($m2->unit_id.' for NOTIFY TEST SDN BHD · ', $all($log)->sole()->body);
        $this->actingAs($log)->get('/notifications/settings')->assertSee('Rental job deleted')->assertDontSee('payment deleted');
    }

    /** Entries that leave To invoice because the job changed are told to accounts as well. */
    public function test_entries_removed_by_a_job_change_are_told(): void
    {
        [$sales, $acc] = [$this->person('sales'), $this->person('accounts')];
        $m = $this->machine();
        $input = ['client_name' => 'NOTIFY TEST SDN BHD', 'machine_id' => $m->id, 'status' => 'confirmed', 'start_date' => today()->toDateString(),
            'end_date' => today()->addDays(4)->toDateString(), 'rental_type' => 'daily', 'rate' => '240'];
        $this->actingAs($sales)->post('/rental', $input);
        $job = RentalJob::latest('id')->first();
        DB::table('user_notifications')->delete();
        $this->actingAs($sales)->put("/rental/{$job->id}", ['rate' => '250'] + $input)->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($sales)->post("/rental/{$job->id}/dates", ['field' => 'end', 'date' => today()->addDays(6)->toDateString()])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([], $this->titles($acc), 'amount changed, nothing removed');
        $this->actingAs($sales)->post("/rental/{$job->id}/dates", ['field' => 'start', 'date' => today()->addDays(2)->toDateString()])->assertSessionHasNoErrors();
        $this->assertSame(['To invoice entry for '.$m->unit_id.' removed: its start date was changed by '.$sales->name], $this->titles($acc));

        $this->actingAs($sales)->post("/rental/{$job->id}/dates", ['field' => 'start', 'date' => today()->toDateString()])->assertSessionHasNoErrors();
        DB::table('user_notifications')->delete();
        $this->actingAs($sales)->put("/rental/{$job->id}", ['status' => 'cancelled'] + $input)->assertSessionHasNoErrors();
        $this->assertSame(['To invoice entry for '.$m->unit_id.' removed: the job was set to Cancelled by '.$sales->name], $this->titles($acc));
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
