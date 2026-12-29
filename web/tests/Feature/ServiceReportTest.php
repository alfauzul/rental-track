<?php

namespace Tests\Feature;

use App\Models\InspectionReport;
use App\Models\Machine;
use App\Models\ServiceCall;
use App\Models\Staff;
use App\Support\Checklists;
use App\Support\Settings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ServiceReportTest extends TestCase
{
    use DatabaseTransactions;

    private function person(string $role): Staff
    {
        return Staff::forceCreate(['name' => 'T '.$role.uniqid(), 'email' => $role.uniqid().'@equip-inc.com', 'role' => $role, 'active' => true, 'must_change_password' => false]);
    }

    private function machine(string $type): Machine
    {
        return Machine::forceCreate(['unit_id' => 'SR-'.uniqid(), 'model' => $type === 'boom_lift' ? 'Z-60/34' : 'GS-4047', 'machine_type' => $type,
            'ownership' => 'own_fleet', 'in_fleet' => true, 'serial_no' => 'SN123', 'pma_no' => 'SL PMA 1', 'pma_expiry' => today()->addYear()]);
    }

    private function driveOn(): void
    {
        config(['services.google.client_id' => 'cid', 'services.google.client_secret' => 'secret']);
        Settings::set('drive_refresh_token', Crypt::encryptString('ref'), 'test');
        Settings::set('drive_root_folder', 'rootF', 'test');
        Settings::set('drive_machines_folder', 'machF', 'test');
        Cache::put('drive_access_token', 'tok', 600);
        $jpg = UploadedFile::fake()->image('p.jpg', 40, 30)->getContent();
        Http::fake(function ($r) use ($jpg) {
            $u = $r->url();

            return match (true) {
                str_contains($u, 'uploadType=resumable') => Http::response('', 200, ['Location' => 'https://www.googleapis.com/upload/session/9']),
                str_contains($u, 'upload/session/9') => Http::response(['id' => 'FILE'.strlen($r->body()), 'md5Checksum' => md5($r->body())]),
                str_contains($u, 'alt=media') => Http::response($jpg, 200, ['Content-Type' => 'image/jpeg']),
                $r->method() === 'GET' => Http::response(['files' => [['id' => 'folderX']]]),
                default => Http::response(['id' => 'okX']),
            };
        });
    }

    /** All visible answers for a report as the form posts them: every item ✓. */
    private function allPass(string $type, string $kind, ?string $interval, ?string $power = null): array
    {
        $ans = [];
        foreach (Checklists::forReport($type, $kind, $interval, $power) as $section => $items) {
            foreach ($items as $it) {
                if ($it['type'] !== 'tire') {
                    $ans["$section-{$it['idx']}"] = 'pass';
                }
            }
        }

        return $ans;
    }

    public function test_checklists_follow_type_kind_and_interval(): void
    {
        $boom = Checklists::sections('boom_lift');
        $this->assertSame([13, 17, 35], array_map('count', array_values($boom)));
        $sc = Checklists::sections('scissor_lift');
        $this->assertSame([11, 11, 19], array_map('count', array_values($sc)));
        $this->assertSame('3.35', end($boom['service_maintenance'])['no']);
        $this->assertSame('32', end($sc['service_maintenance'])['no']);
        // Receiving: general + pre-op + function only.
        $this->assertSame(['pre_operational', 'function_test'], array_keys(Checklists::forReport('scissor_lift', 'receiving', null)));
        $m = fn ($t, $k, $i) => count(Checklists::forReport($t, $k, $i)['service_maintenance']);
        $this->assertSame(3, $m('scissor_lift', 'pdi', 'Daily / Every 8 Hours'));
        $this->assertSame(10, $m('scissor_lift', 'pm', 'First Quarterly / Every 250 Hours'));
        $this->assertSame(14, $m('scissor_lift', 'pm', 'Semi-Annually / Every 500 Hours'));
        $this->assertSame(19, $m('scissor_lift', 'pm', 'Annually / Every 1000 Hours'));
        $this->assertSame(26, $m('boom_lift', 'pm', 'Third Quarterly / Every 750 Hours'));
        $this->assertSame(28, $m('boom_lift', 'pm', 'Semi-Annually / Every 500 Hours'));
        $this->assertSame(35, $m('boom_lift', 'pm', 'Fourth Quarterly / Every 1000 Hours'));
    }

    public function test_awp_checklist_and_report(): void
    {
        Storage::fake('local');
        $awp = Checklists::sections('awp');
        $this->assertSame([18, 8, 29], array_map('count', array_values($awp)));
        $this->assertSame('3.1', $awp['service_maintenance'][0]['no']);
        $this->assertSame('3.29', end($awp['service_maintenance'])['no']);
        $m = fn ($k, $i) => count(Checklists::forReport('awp', $k, $i)['service_maintenance']);
        $this->assertSame(12, $m('receiving', null));   // PDI and RI follow the daily inspection (checklist A)
        $this->assertSame(12, $m('pdi', null));
        $this->assertSame(24, $m('pm', 'First Quarterly / Every 250 Hours'));
        $this->assertSame(24, $m('pm', 'Semi-Annually / Every 500 Hours'));
        $this->assertSame(29, $m('pm', 'Annually / Every 1000 Hours'));

        $svc = $this->person('service');
        $mc = $this->machine('awp');
        $sig = 'data:image/png;base64,'.base64_encode(UploadedFile::fake()->image('s.png', 60, 20)->getContent());
        $this->actingAs($svc)->get('/service/reports/new?kind=receiving')->assertOk()->assertSee('Test Outrigger Interlock')->assertSee('Auxiliary batteries')->assertDontSee('Adjustable glide pads')->assertDontSee('Checklist A');
        $this->actingAs($svc)->post('/service/reports', ['kind' => 'receiving', 'machine_id' => $mc->id, 'report_date' => now()->format('Y-m-d\TH:i'),
            'hourmeter' => '12', 'inspection_type' => 'Daily / Every 8 Hours', 'power_type' => 'DC', 'ans' => $this->allPass('awp', 'receiving', null, 'DC'),
            'checks' => array_fill(0, 8, 'Yes'), 'inspected_by_name' => 'Zaw', 'inspected_signature' => $sig, 'action' => 'complete']);
        $r = InspectionReport::latest('id')->first();
        $this->assertMatchesRegularExpression('/^PM-AWP-\d{4}$/', $r->report_no);
        $this->assertSame('awp', $r->machine_type);
        $this->assertSame('completed', $r->status, (string) session('error'));
        $this->assertSame(12, DB::table('checklist_answers')->where('report_id', $r->id)->where('section', 'service_maintenance')->count());
        Storage::disk('local')->assertExists('reports/'.$r->report_no.'.pdf');
        $this->actingAs($svc)->get("/service/reports/{$r->id}")->assertSee('Sequencing cables')->assertSee('Interlock system');
    }

    public function test_service_call_before_and_after_photos(): void
    {
        $svc = $this->person('service');
        $view = $this->person('view_only');
        DB::table('staff_access')->insert(['staff_id' => $view->id, 'module' => 'service', 'level' => 'view']);
        $call = ServiceCall::create(['machine_id' => $this->machine('boom_lift')->id, 'reported_at' => now(), 'issue' => 'Hose leak', 'closed' => false,
            'photo_before_url' => 'https://example.com/glide-before.jpg']);
        $other = ServiceCall::create(['machine_id' => $call->machine_id, 'reported_at' => now(), 'issue' => 'Other', 'closed' => false]);
        $page = "/service/calls/{$call->id}";
        $json = ['Accept' => 'application/json'];
        $send = fn ($slot, $file = null, $as = null) => $this->actingAs($as ?? $svc)->post("$page/photos", ['slot' => $slot, 'photo' => $file ?? UploadedFile::fake()->image('p.jpg', 50, 40)], $json);

        // Drive off: the page says so and nothing is saved.
        $this->actingAs($svc)->get($page)->assertOk()->assertSee('Before repair')->assertSee('After repair')->assertSee('Google Drive is not connected');
        $send('before')->assertStatus(422);
        $this->assertSame(0, $call->photos()->count());

        $this->driveOn();
        $this->actingAs($svc)->get($page)->assertSee('capture="environment"', false)->assertSee('glide-before.jpg');
        $before = $send('before')->assertOk()->assertJsonStructure(['id', 'url', 'delete'])->json('id');
        $send('after')->assertOk();
        $send('after')->assertOk();
        $send('during')->assertStatus(422);
        $send('after', UploadedFile::fake()->create('x.pdf', 10, 'application/pdf'))->assertStatus(422)
            ->assertJsonFragment(['message' => 'That file is not a photo the app can read. Use a JPG or PNG.']);
        $this->assertSame(['before' => 1, 'after' => 2], $call->photos()->get()->countBy('slot')->all());
        Http::assertSent(fn ($q) => str_contains($q->url(), 'uploadType=resumable') && str_starts_with($q['name'] ?? '', $call->number().' - before - '));

        // View only: sees the photos, can't add or remove.
        $this->actingAs($view)->get($page)->assertOk()->assertSee('Before repair photo')->assertDontSee('type="file"', false)->assertDontSee('photo-remove');
        $send('after', null, $view)->assertForbidden();
        $this->actingAs($view)->delete("$page/photos/$before", [], $json)->assertForbidden();

        // A photo is only removed through its own call; a closed call still takes photos but keeps what it has.
        $this->actingAs($svc)->delete("/service/calls/{$other->id}/photos/$before", [], $json)->assertNotFound();
        $call->update(['closed' => true, 'closed_at' => now()]);
        $send('after')->assertOk();
        $this->actingAs($svc)->get($page)->assertSee('type="file"', false)->assertDontSee('photo-remove');
        $this->actingAs($svc)->delete("$page/photos/$before", [], $json)->assertForbidden();
        $call->update(['closed' => false]);
        $this->actingAs($svc)->delete("$page/photos/$before", [], $json)->assertOk();
        $this->assertSame(3, $call->photos()->count());

        // At most 10 of each.
        foreach (range(4, ServiceCall::MAX_PHOTOS) as $_) {
            $send('after')->assertOk();
        }
        $send('after')->assertStatus(422)->assertJsonFragment(['message' => 'Up to 10 photos each for before and after. Remove one first.']);
    }

    public function test_draft_resume_complete_and_pdf(): void
    {
        Storage::fake('local');
        $this->driveOn();
        $svc = $this->person('service');
        $other = $this->person('service');
        $m = $this->machine('boom_lift');
        $interval = 'Semi-Annually / Every 500 Hours';

        $this->actingAs($svc)->get('/service/reports/new?kind=pm')->assertOk()->assertSee('then the power option, to see its checklist')
            ->assertSee('Grease Platform Overload Mechanism')->assertSee('Up/Down & Enable function');

        // First save: a draft with half the checklist.
        $ans = $this->allPass('boom_lift', 'pm', $interval);
        $half = array_slice($ans, 0, 10, true);
        $this->actingAs($svc)->post('/service/reports', ['kind' => 'pm', 'machine_id' => $m->id, 'report_date' => now()->format('Y-m-d\TH:i'),
            'hourmeter' => '7220.8', 'inspection_type' => $interval, 'power_type' => 'RT', 'ans' => $half, 'tire_type' => 'Foam',
            'battery_total' => '48.8', 'battery_cca' => '650', 'battery' => ['6.1', '6.2'], 'inspected_by_name' => 'Saiful', 'action' => 'draft'])
            ->assertSessionHas('status');
        $r = InspectionReport::latest('id')->first();
        $this->assertSame('draft', $r->status);
        $this->assertSame(12, DB::table('checklist_answers')->where('report_id', $r->id)->count()); // 10 + tire + CCA
        $this->assertEquals(['Battery Total Voltage' => 48.8, 'Battery 1' => 6.1, 'Battery 2' => 6.2], $r->batteries()->map(fn ($v) => (float) $v)->all());

        // Resume: the form shows the saved answers; completing early lists what is missing.
        $this->actingAs($svc)->get("/service/reports/{$r->id}/edit")->assertOk()->assertSee($r->report_no)->assertSee('value="48.8"', false)
            ->assertSee('Save draft')
            // Each photo can be taken with the camera or picked from the device (zul 23 Dec).
            ->assertSee('<input type="file" accept="image/*" capture="environment">', false)->assertSee('<input type="file" accept="image/*" >', false)
            ->assertSee('<input type="file" accept="image/*"  multiple >', false);
        $this->actingAs($svc)->put("/service/reports/{$r->id}", ['kind' => 'pm', 'report_date' => now()->format('Y-m-d\TH:i'), 'hourmeter' => '7220.8',
            'inspection_type' => $interval, 'power_type' => 'RT', 'ans' => $half, 'tire_type' => 'Foam', 'inspected_by_name' => 'Saiful', 'action' => 'complete'])
            ->assertRedirect("/service/reports/{$r->id}/edit")->assertSessionHas('error', fn ($e) => str_contains($e, 'general check') && str_contains($e, "inspector's signature"));
        $this->assertSame('draft', $r->fresh()->status);

        // Photos go to Drive (report folder under the machine).
        $this->actingAs($svc)->post("/service/reports/{$r->id}/photos", ['slot' => 'A1', 'photo' => UploadedFile::fake()->image('t.jpg', 50, 40)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonStructure(['id', 'url']);
        $this->actingAs($svc)->post("/service/reports/{$r->id}/photos", ['slot' => 'additional', 'title' => 'Dent', 'photo' => UploadedFile::fake()->image('d.jpg', 50, 40)], ['Accept' => 'application/json'])->assertOk();
        $this->actingAs($svc)->post("/service/reports/{$r->id}/photos", ['slot' => 'Z9', 'photo' => UploadedFile::fake()->image('d.jpg')], ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertSame(2, $r->photos()->count());
        Http::assertSent(fn ($q) => str_contains($q->url(), 'uploadType=resumable') && str_starts_with($q['name'] ?? '', $r->report_no.' - A1 - '));

        // Complete: everything answered + signature -> PDF stored + on Drive.
        $sig = 'data:image/png;base64,'.base64_encode(UploadedFile::fake()->image('s.png', 60, 20)->getContent());
        $this->actingAs($svc)->put("/service/reports/{$r->id}", ['kind' => 'pm', 'report_date' => now()->format('Y-m-d\TH:i'), 'hourmeter' => '7220.8',
            'inspection_type' => $interval, 'power_type' => 'RT', 'ans' => $ans, 'tire_type' => 'Foam', 'checks' => array_fill(0, 8, 'Yes'), 'parts' => ['V-Belt'],
            'inspected_by_name' => 'Saiful', 'inspected_signature' => $sig, 'checked_by_name' => 'Client', 'category' => 'Claimable', 'action' => 'complete'])
            ->assertRedirect("/service/reports/{$r->id}");
        $r->refresh();
        $this->assertSame('completed', $r->status);
        $this->assertNotNull($r->completed_at);
        $this->assertStringStartsWith('https://drive.google.com/file/d/FILE', $r->pdf_url);
        Storage::disk('local')->assertExists('reports/'.$r->report_no.'.pdf');
        $this->assertStringStartsWith('%PDF', Storage::disk('local')->get('reports/'.$r->report_no.'.pdf'));
        $this->actingAs($svc)->get("/service/reports/{$r->id}")->assertSee('Open PDF')->assertSee('Pre-operational')->assertSee('Grease Platform Overload')
            ->assertSee('fold-head', false);
        // Popup after Complete; others with service access are notified "<unit> Semi-annual service is completed by Saiful".
        $this->actingAs($svc)->withSession(['completed' => $r->report_no])->get("/service/reports/{$r->id}")->assertSee('done-pop', false)
            ->assertSee('Semi-annual service is completed by Saiful');
        $this->assertDatabaseHas('user_notifications', ['staff_id' => $other->id, 'type' => 'report_completed', 'title' => $m->unit_id.' Semi-annual service is completed by Saiful']);
        // Complete sent again (double tap / Back): back to the report, not an error page.
        $this->actingAs($svc)->put("/service/reports/{$r->id}", ['kind' => 'pm', 'report_date' => now()->format('Y-m-d\TH:i'), 'inspected_by_name' => 'Saiful', 'action' => 'complete'])
            ->assertRedirect("/service/reports/{$r->id}")->assertSessionHas('completed', $r->report_no);
        $res = $this->actingAs($svc)->get("/service/reports/{$r->id}/pdf");
        $res->assertOk()->assertHeader('Content-Type', 'application/pdf');
        // "Open PDF" goes through the app, not to the company's private Drive file (zul 24 Dec).
        $this->actingAs($svc)->get("/service/reports/{$r->id}")->assertSee("/service/reports/{$r->id}/pdf", false)->assertDontSee('drive.google.com', false);
        $this->actingAs($svc)->withSession(['completed' => $r->report_no])->get("/service/reports/{$r->id}")->assertDontSee('drive.google.com', false);

        // Completed: no more edits; admin can reopen.
        $this->actingAs($svc)->get("/service/reports/{$r->id}/edit")->assertRedirect("/service/reports/{$r->id}");
        $this->actingAs($svc)->post("/service/reports/{$r->id}/reopen")->assertForbidden();
        $this->actingAs($this->person('admin'))->post("/service/reports/{$r->id}/reopen")->assertRedirect("/service/reports/{$r->id}/edit");
        $this->assertSame('draft', $r->fresh()->status);
        Cache::forget('drive_access_token');
    }

    public function test_service_supervisors_reopen_completed_reports(): void
    {
        $m = $this->machine('scissor_lift');
        $r = InspectionReport::create(['report_no' => 'PM-S-'.uniqid(), 'machine_id' => $m->id, 'machine_type' => 'scissor_lift', 'kind' => 'pm',
            'status' => 'completed', 'report_date' => now(), 'inspected_by_name' => 'Ali']);
        $url = "/service/reports/{$r->id}";
        $as = function (string $role, string $hrRole): Staff {
            $s = $this->person($role);
            DB::table('hr_profiles')->insert(['staff_id' => $s->id, 'role' => $hrRole, 'work_type' => 'workshop', 'in_hr' => true]);

            return $s;
        };

        // Not a technician, nor a supervisor of another team (even with Service Edit), nor one whose Service is lowered to View.
        $sales = $as('sales', 'supervisor');
        $viewer = $as('service', 'supervisor');
        DB::table('staff_access')->insert([['staff_id' => $sales->id, 'module' => 'service', 'level' => 'edit'], ['staff_id' => $viewer->id, 'module' => 'service', 'level' => 'view']]);
        foreach ([$as('service', 'staff'), $this->person('service'), $sales, $viewer] as $p) {
            $this->actingAs($p)->get($url)->assertOk()->assertDontSee('Reopen</button>', false);
            $this->actingAs($p)->post("$url/reopen")->assertForbidden();
        }
        $this->assertSame('completed', $r->fresh()->status);

        $boss = $as('service', 'supervisor');
        $this->actingAs($boss)->get($url)->assertSee('Reopen</button>', false);
        $this->actingAs($boss)->get("$url/edit")->assertRedirect($url)->assertSessionHas('status', $r->report_no.' is completed. Tap Reopen to correct it.');
        $this->actingAs($boss)->post("$url/reopen")->assertRedirect("$url/edit");
        $this->assertSame('draft', $r->fresh()->status);
        $this->actingAs($boss)->get("$url/edit")->assertOk();
    }

    public function test_report_pdf_opens_for_service_or_fleet_access_without_drive(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('reports/PM-B-T1.pdf', '%PDF-stored');
        $m = $this->machine('boom_lift');
        $row = fn (array $a) => InspectionReport::create($a + ['machine_id' => $m->id, 'machine_type' => 'boom_lift', 'kind' => 'pdi', 'status' => 'completed', 'report_date' => now()]);
        $new = $row(['report_no' => 'PM-B-T1', 'pdf_file' => 'reports/PM-B-T1.pdf', 'pdf_url' => 'https://drive.google.com/file/d/PRIVATE12345/view']);
        $old = $row(['report_no' => 'PM-B-T2', 'glide_row_id' => 'g-'.uniqid(), 'pdf_url' => 'https://drive.google.com/file/d/GLIDE1234567/view?usp=drivesdk']);
        $lost = $row(['report_no' => 'PM-B-T3', 'pdf_file' => 'reports/gone.pdf', 'pdf_url' => 'https://drive.google.com/file/d/PRIVATE67890/view']);
        $draft = $row(['report_no' => 'PM-B-T4', 'status' => 'draft']);
        $with = function (array $levels) {
            $p = $this->person('view_only');
            foreach ($levels + ['service' => 'none', 'master' => 'none'] as $module => $level) {
                DB::table('staff_access')->updateOrInsert(['staff_id' => $p->id, 'module' => $module], ['level' => $level]);
            }

            return $p;
        };

        $service = $with(['service' => 'view']);
        $this->assertSame('%PDF-stored', $this->actingAs($service)->get("/service/reports/{$new->id}/pdf")->assertOk()->getContent());
        // The original PDF of a Glide report opens on Drive (those are shared by link).
        $this->actingAs($service)->get("/service/reports/{$old->id}/pdf")->assertRedirect($old->pdf_url);
        // Stored copy missing: made again from the report, not sent to the private Drive file.
        $this->assertStringStartsWith('%PDF', $this->actingAs($service)->get("/service/reports/{$lost->id}/pdf")->assertOk()->getContent());
        $this->actingAs($service)->get("/service/reports/{$draft->id}/pdf")->assertOk();

        // Fleet access only: the PDF links on the machine page open, drafts don't.
        $fleet = $with(['master' => 'view']);
        $this->actingAs($fleet)->get("/fleet/{$m->id}")->assertOk()->assertSee("/service/reports/{$new->id}/pdf", false)->assertDontSee('drive.google.com', false);
        $this->actingAs($fleet)->get("/service/reports/{$new->id}/pdf")->assertOk();
        $this->actingAs($fleet)->get("/service/reports/{$draft->id}/pdf")->assertForbidden();
        $this->actingAs($with([]))->get("/service/reports/{$new->id}/pdf")->assertForbidden();
        auth()->logout();
        $this->get("/service/reports/{$new->id}/pdf")->assertRedirect('/login');
    }

    public function test_receiving_has_no_maintenance_and_scissor_pdf_renders(): void
    {
        Storage::fake('local');
        $svc = $this->person('service');
        $m = $this->machine('scissor_lift');
        $ans = $this->allPass('scissor_lift', 'receiving', null);
        $this->assertCount(21, $ans); // 10 pre-op checks (+ tire) + 11 function
        $sig = 'data:image/png;base64,'.base64_encode(UploadedFile::fake()->image('s.png', 60, 20)->getContent());
        $this->actingAs($svc)->post('/service/reports', ['kind' => 'receiving', 'machine_id' => $m->id, 'report_date' => now()->format('Y-m-d\TH:i'),
            'hourmeter' => '369.9', 'inspection_type' => 'Daily / Every 8 Hours', 'power_type' => 'RT', 'ans' => $ans + ['service_maintenance-0' => 'pass'], 'tire_type' => 'Solid',
            'checks' => array_fill(0, 8, 'N/A'), 'inspected_by_name' => 'Zaw', 'inspected_signature' => $sig, 'action' => 'complete']);
        $r = InspectionReport::latest('id')->first();
        $this->assertStringStartsWith('PM-S-', $r->report_no);
        $this->assertSame('completed', $r->status, (string) session('error'));
        $this->assertSame(0, DB::table('checklist_answers')->where('report_id', $r->id)->where('section', 'service_maintenance')->count());
        $this->assertStringEndsWith("/service/reports/{$r->id}/pdf", $r->pdf_url); // Drive not connected: the app keeps it
        $this->actingAs($svc)->get("/service/reports/{$r->id}")->assertDontSee('Service / maintenance');
        // Draft list filter + draft delete.
        $this->actingAs($svc)->post('/service/reports', ['kind' => 'receiving', 'machine_id' => $m->id, 'report_date' => now()->format('Y-m-d\TH:i'), 'inspected_by_name' => 'Zaw']);
        $d = InspectionReport::latest('id')->first();
        $this->actingAs($svc)->get('/service/reports?kind=receiving')->assertSee('not completed yet');
        $this->actingAs($svc)->get('/service/reports?kind=receiving&status=draft')->assertSee($d->report_no)->assertDontSee($r->report_no);
        $this->actingAs($svc)->post("/service/reports/{$d->id}/photos", ['slot' => 'A1', 'photo' => UploadedFile::fake()->image('t.jpg')], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJson(['message' => 'Google Drive is not connected, so photos cannot be saved. An admin can connect it under Settings > Google Drive.']);
        $this->actingAs($svc)->delete("/service/reports/{$d->id}")->assertRedirect();
        $this->assertNotNull($d->fresh()->deleted_at);
        $this->actingAs($svc)->delete("/service/reports/{$r->id}")->assertForbidden();
    }

    public function test_mob_demob_is_only_on_others_reports(): void
    {
        $svc = $this->person('service');
        $m = $this->machine('scissor_lift');
        foreach (['pm', 'pdi', 'receiving'] as $kind) {
            $this->actingAs($svc)->get("/service/reports/new?kind=$kind")->assertOk()->assertDontSee('name="mob_demob"', false);
        }
        $this->actingAs($svc)->get('/service/reports/new?kind=others')->assertOk()->assertSee('name="mob_demob"', false);

        $pdf = fn (InspectionReport $r) => \App\Support\ReportPdf::html($r);
        foreach (['pm', 'pdi', 'receiving', 'others'] as $kind) {
            // An older report keeps the value it was saved with when it is edited, even though it no longer shows.
            $r = InspectionReport::create(['machine_id' => $m->id, 'machine_type' => 'scissor_lift', 'kind' => $kind, 'status' => 'draft', 'report_no' => "T-$kind", 'report_date' => now(), 'mob_demob' => 'Demob']);
            $this->actingAs($svc)->put("/service/reports/{$r->id}", ['kind' => $kind, 'report_date' => now()->format('Y-m-d\TH:i'), 'inspected_by_name' => 'Zaw'] + ($kind === 'others' ? ['mob_demob' => 'Mob'] : []))->assertSessionHasNoErrors();
            $this->assertSame($kind === 'others' ? 'Mob' : 'Demob', $r->refresh()->mob_demob);
            $page = $this->actingAs($svc)->get("/service/reports/{$r->id}")->assertOk();
            $kind === 'others' ? $page->assertSee('<dt>MOB / DEMOB</dt>', false) : $page->assertDontSee('<dt>MOB / DEMOB</dt>', false);
            $this->assertSame($kind === 'others', str_contains($pdf($r), ' DEMOB'), $kind);
        }
    }

    public function test_power_option_trims_the_checklist(): void
    {
        $count = fn ($t, $p) => array_map('count', array_values(Checklists::sections($t, $p)));
        $this->assertSame([13, 17, 35], $count('boom_lift', 'RT'));
        $this->assertSame([10, 17, 27], $count('boom_lift', 'DC'));
        $this->assertSame([8, 11, 13], $count('scissor_lift', 'DC'));
        $this->assertSame([16, 8, 28], $count('awp', 'AC'));
        $keys = fn ($t, $p) => collect(Checklists::sections($t, $p))->flatten(1)->pluck('key')->implode('|');
        $this->assertStringNotContainsString('Fuel Level', $keys('scissor_lift', 'DC'));
        $this->assertStringNotContainsString('Engine', $keys('boom_lift', 'DC'));
        $this->assertStringContainsString('Inspect Hydraulic Tank Cap Venting System', $keys('boom_lift', 'DC'));
        $this->assertStringNotContainsString('Inspect Hydraulic Tank Cap Venting System', $keys('boom_lift', null)); // Glide reports unchanged
        $this->assertStringNotContainsString('Battery :', $keys('awp', 'AC'));
        $this->assertSame('3.27', end(Checklists::sections('boom_lift', 'DC')['service_maintenance'])['no']);
        $this->assertArrayNotHasKey('E1', Checklists::photoGroups('boom_lift', 'DC')['Others']);
        $this->assertArrayHasKey('E1', Checklists::photoGroups('boom_lift', 'RT')['Others']);
        $this->assertNotContains('Fuel Filter', Checklists::parts('scissor_lift', 'DC'));
        $this->assertContains('Fuel Filter', Checklists::parts('scissor_lift', 'RT'));
        $this->assertSame('DC', Checklists::guessPower('boom_lift', 'Z-45/25J DC'));
        $this->assertSame('RT', Checklists::guessPower('boom_lift', 'Z-45/25J RT'));
        $this->assertSame('RT', Checklists::guessPower('scissor_lift', 'GS-5390'));
        $this->assertSame('DC', Checklists::guessPower('scissor_lift', 'GS-3246'));
        $this->assertSame('AC', Checklists::guessPower('awp', 'AWP-30S AC'));
    }

    public function test_scissor_pm_answers_land_on_their_items(): void
    {
        // Scissor maintenance levels are mixed, so the form names answers by the item's place in the full list.
        Storage::fake('local');
        $svc = $this->person('service');
        $m = $this->machine('scissor_lift');
        $items = Checklists::sections('scissor_lift', 'DC')['service_maintenance'];
        $batt = collect($items)->firstWhere('key', 'Inspect Batteries');
        $this->actingAs($svc)->get('/service/reports/new?kind=pm')->assertSee('name="ans[service_maintenance-'.$batt['idx'].']"', false);
        $this->actingAs($svc)->post('/service/reports', ['kind' => 'pm', 'machine_id' => $m->id, 'report_date' => now()->format('Y-m-d\TH:i'),
            'inspection_type' => 'First Quarterly / Every 250 Hours', 'power_type' => 'DC', 'inspected_by_name' => 'Zaw', 'action' => 'draft',
            'ans' => ['service_maintenance-'.$batt['idx'] => 'fail']]);
        $r = InspectionReport::latest('id')->first();
        $this->assertSame('fail', $r->answers()['service_maintenance']['Inspect Batteries']['result']);
        $this->assertSame('DC', $r->power());
    }

    /** The DC and RT lists share field names, so a tick in the hidden one makes the browser drop the visible one. */
    public function test_draft_ticks_only_the_checklist_in_use(): void
    {
        Storage::fake('local');
        $svc = $this->person('service');
        foreach (['scissor_lift' => ['DC', 'RT'], 'boom_lift' => ['DC', 'RT'], 'awp' => ['DC', 'AC']] as $type => $options) {
            foreach ($options as $power) {
                $ans = $this->allPass($type, 'receiving', null, $power);
                $m = $this->machine($type);
                $m->update(['boom_type' => $power]);
                $this->actingAs($svc)->post('/service/reports', ['kind' => 'receiving', 'machine_id' => $m->id,
                    'report_date' => now()->format('Y-m-d\TH:i'), 'power_type' => $power, 'inspected_by_name' => 'Zaw', 'action' => 'draft', 'ans' => $ans]);
                $r = InspectionReport::latest('id')->first();
                $dom = new \DOMDocument;
                @$dom->loadHTML($this->actingAs($svc)->get("/service/reports/{$r->id}/edit")->assertOk()->getContent());
                $ticks = [];
                foreach ((new \DOMXPath($dom))->query('//input[@type="radio" and @checked and starts-with(@name, "ans[")]') as $i) {
                    for ($w = $i; ! $w->hasAttribute('data-power'); $w = $w->parentNode);
                    $ticks[$w->getAttribute('data-power')][$i->getAttribute('name')] = $i->getAttribute('value');
                }
                $this->assertSame([$power], array_keys($ticks), "$type $power");
                $this->assertCount(count($ans), $ticks[$power], "$type $power");
            }
        }
    }

    /** Client and date on top, the client machine's model + serial no. under the type (zul 29 Dec). */
    public function test_machine_fields_keep_their_order(): void
    {
        $svc = $this->person('service');
        $order = ['name="customer"', 'name="report_date"', 'name="site_location"', '>Machine type', 'name="client_model"', 'name="client_serial_no"', '>Power option', 'name="hourmeter"', 'name="inspection_type"', 'name="category"'];
        foreach (['pm', 'pdi', 'receiving', 'others'] as $kind) {
            $this->actingAs($svc)->get("/service/reports/new?kind=$kind")->assertOk()->assertSeeInOrder(array_merge(['name="machine_id"', 'id="rep-client"'], $order), false);
        }
        $body = ['kind' => 'pm', 'report_date' => now()->format('Y-m-d\TH:i'), 'inspected_by_name' => 'Zaw', 'power_type' => 'DC', 'action' => 'draft'];
        $this->actingAs($svc)->post('/service/reports', $body + ['client_machine' => '1', 'client_model' => 'Z-45', 'client_serial_no' => 'Z1', 'client_type' => 'boom_lift']);
        $this->actingAs($svc)->get('/service/reports/'.InspectionReport::latest('id')->first()->id.'/edit')->assertOk()->assertSeeInOrder($order, false)->assertSee('value="Z1" id="rep-serial"  required', false);
        $this->actingAs($svc)->post('/service/reports', $body + ['machine_id' => $this->machine('scissor_lift')->id]);
        $this->actingAs($svc)->get('/service/reports/'.InspectionReport::latest('id')->first()->id.'/edit')->assertOk()->assertSeeInOrder($order, false)->assertSee('value="GS-4047" id="rep-model" disabled', false)->assertSee('value="SN123" id="rep-serial" disabled', false);
    }

    /** Own machines: power option comes from Fleet, else the model; it is picked only when neither gives one (zul 29 Dec). */
    public function test_own_machine_power_option_follows_the_machine(): void
    {
        $svc = $this->person('service');
        $save = function (Machine $m, array $more = [], ?InspectionReport $r = null) use ($svc) {
            $body = $more + ['kind' => 'pm', 'machine_id' => $m->id, 'report_date' => now()->format('Y-m-d\TH:i'), 'inspected_by_name' => 'Zaw', 'action' => 'draft'];
            $r ? $this->actingAs($svc)->put("/service/reports/{$r->id}", $body)->assertSessionHasNoErrors() : $this->actingAs($svc)->post('/service/reports', $body)->assertSessionHasNoErrors();

            return $r ? $r->fresh() : InspectionReport::latest('id')->first();
        };
        // Not set in Fleet: from the model (Z-60/34 = RT). Once set in Fleet, a draft follows it.
        $m = $this->machine('boom_lift');
        $r = $save($m, ['power_type' => 'DC']);
        $this->assertSame('RT', $r->power_type);
        $m->update(['boom_type' => 'DC']);
        $this->assertSame(['DC', 'DC'], array_values($save($m, [], $r)->only('power_type', 'boom_type')));
        // A draft with another option than the model gives (picked before this update) keeps it.
        $m->update(['boom_type' => null]);
        $this->assertSame('DC', $save($m, [], $r)->power_type);
        // Nothing to go by: the inspector picks it, and can change it.
        $m2 = $this->machine('boom_lift');
        $m2->update(['model' => null]);
        $r = $save($m2, ['power_type' => 'DC']);
        $this->assertSame('DC', $r->power_type);
        $this->assertSame('RT', $save($m2, ['power_type' => 'RT'], $r)->power_type);
        $this->assertNull(Checklists::guessPower('awp', null));
    }

    /** A saved draft put on the wrong machine or tick is corrected on the draft itself (zul 29 Dec, update-142). */
    public function test_draft_machine_can_be_corrected(): void
    {
        Storage::fake('local');
        $this->driveOn();
        $svc = $this->person('service');
        $body = ['kind' => 'receiving', 'report_date' => now()->format('Y-m-d\TH:i'), 'inspected_by_name' => 'Zaw', 'action' => 'draft', 'hourmeter' => '700.5'];
        $client = $body + ['client_machine' => '1', 'client_model' => 'Z45dc', 'client_serial_no' => 'S1', 'client_type' => 'boom_lift', 'power_type' => 'DC', 'customer' => 'ABC'];
        $ans = $this->allPass('boom_lift', 'receiving', null, 'DC');
        $this->actingAs($svc)->post('/service/reports', $client + ['ans' => $ans]);
        $r = InspectionReport::latest('id')->first();
        $no = $r->report_no;
        \App\Models\Photo::create(['report_id' => $r->id, 'slot' => 'A1', 'drive_file_id' => 'P1']);
        $this->actingAs($svc)->get("/service/reports/{$r->id}/edit")->assertOk()->assertSee('name="machine_id"', false)->assertSee('id="rep-client" checked', false);
        $r->update(['completed_at' => now()->subDay()]); // completed once, then reopened, as zul's

        // Unticked without a machine: refused, nothing changes.
        $this->actingAs($svc)->put("/service/reports/{$r->id}", $body + ['machine_id' => ''])->assertSessionHasErrors('machine_id');
        // Same type: number, answers and photos stay.
        $m = $this->machine('boom_lift');
        $m->update(['boom_type' => 'DC']);
        $this->actingAs($svc)->put("/service/reports/{$r->id}", $body + ['machine_id' => $m->id, 'ans' => $ans])->assertSessionHasNoErrors();
        $r = InspectionReport::find($r->id);
        $this->assertSame([$no, false, $m->id, 'boom_lift', 'Own fleet', null, null, 'DC'], array_values($r->only('report_no', 'client_machine', 'machine_id', 'machine_type', 'customer', 'client_model', 'client_serial_no', 'power_type')));
        $this->assertCount(count($ans), $r->answers()['pre_operational'] + $r->answers()['function_test']);
        $this->assertSame('A1', $r->photos()->first()->slot);
        $this->assertSame(700.5, $m->fresh()->current_hourmeter);
        Http::assertSent(fn ($q) => $q->method() === 'PATCH' && str_contains($q->url(), 'addParents=') || $q->method() === 'PATCH' && $q['name'] === $no);

        // Another type: next number of that type, photos kept as additional ones.
        $s = $this->machine('scissor_lift');
        $this->actingAs($svc)->put("/service/reports/{$r->id}", $body + ['machine_id' => $s->id])->assertSessionHasNoErrors()->assertSessionHas('status', fn ($t) => str_starts_with($t, $no.' is now PM-S-'));
        $r = InspectionReport::find($r->id);
        $this->assertStringStartsWith('PM-S-', $r->report_no);
        $this->assertSame([], $r->answers());
        $this->assertSame(['additional', 'Tire condition - Forward right'], array_values($r->photos()->first()->only('slot', 'title')));
        // Back to a client's machine; a page opened before the update sends no machine fields and keeps it.
        $this->actingAs($svc)->put("/service/reports/{$r->id}", array_merge($client, ['client_type' => 'scissor_lift']))->assertSessionHasNoErrors();
        $r = InspectionReport::find($r->id);
        $this->assertSame([true, null, 'ABC', 'Z45dc'], array_values($r->only('client_machine', 'machine_id', 'customer', 'client_model')));
        $this->actingAs($svc)->put("/service/reports/{$r->id}", $body + ['client_model' => 'Z2', 'client_serial_no' => 'S1', 'power_type' => 'DC'])->assertSessionHasNoErrors();
        $this->assertSame([true, 'Z2'], array_values(InspectionReport::find($r->id)->only('client_machine', 'client_model')));
    }

    /** AWPs have no hour meter (zul 29 Dec, update-142). */
    public function test_awp_completes_without_hourmeter(): void
    {
        Storage::fake('local');
        $svc = $this->person('service');
        $body = fn ($type) => ['kind' => 'receiving', 'machine_id' => $this->machine($type)->id, 'report_date' => now()->format('Y-m-d\TH:i'), 'inspected_by_name' => 'Zaw', 'action' => 'complete'];
        $this->actingAs($svc)->post('/service/reports', $body('scissor_lift'))->assertSessionHas('error', fn ($e) => str_contains($e, 'hourmeter'));
        $this->actingAs($svc)->post('/service/reports', $body('awp') + ['hourmeter' => '12'])->assertSessionHas('error', fn ($e) => ! str_contains($e, 'hourmeter'));
        $r = InspectionReport::latest('id')->first();
        $this->assertNull($r->hourmeter);
        $this->actingAs($svc)->get("/service/reports/{$r->id}")->assertSee('Not applicable');
    }

    /** New reports start as Non-Claimable; a saved one keeps its category, also an empty one. */
    public function test_category_buttons(): void
    {
        $svc = $this->person('service');
        $picked = fn ($page) => preg_match_all('/name="category" value="([\w-]+)" checked/', $page->getContent(), $x) ? $x[1] : [];
        $this->assertSame(['Non-Claimable'], $picked($this->actingAs($svc)->get('/service/reports/new?kind=pm')));
        $this->actingAs($svc)->post('/service/reports', ['kind' => 'pm', 'machine_id' => $this->machine('boom_lift')->id, 'report_date' => now()->format('Y-m-d\TH:i'), 'inspected_by_name' => 'Zaw', 'action' => 'draft']);
        $r = InspectionReport::latest('id')->first();
        $this->assertSame([], $picked($this->actingAs($svc)->get("/service/reports/{$r->id}/edit")));
        $r->update(['category' => 'Claimable']);
        $this->assertSame(['Claimable'], $picked($this->actingAs($svc)->get("/service/reports/{$r->id}/edit")));
    }

    public function test_client_machine_report(): void
    {
        Storage::fake('local');
        $this->driveOn();
        $svc = $this->person('service');
        $this->actingAs($svc)->get('/service/reports/new?kind=pdi')->assertOk()->assertSee("Client's machine")->assertSee('Machine serial no.');

        // Model, serial, type and power are needed.
        $this->actingAs($svc)->post('/service/reports', ['kind' => 'pm', 'client_machine' => '1', 'report_date' => now()->format('Y-m-d\TH:i'), 'inspected_by_name' => 'Zaw'])
            ->assertSessionHasErrors(['client_model', 'client_serial_no', 'client_type', 'power_type']);
        $this->actingAs($svc)->post('/service/reports', ['kind' => 'pm', 'client_machine' => '1', 'client_model' => 'Genie AWP-25S', 'client_serial_no' => 'AWP1',
            'client_type' => 'awp', 'power_type' => 'RT', 'report_date' => now()->format('Y-m-d\TH:i'), 'inspected_by_name' => 'Zaw'])
            ->assertSessionHasErrors(['power_type']);

        $interval = 'First Quarterly / Every 250 Hours';
        $sig = 'data:image/png;base64,'.base64_encode(UploadedFile::fake()->image('s.png', 60, 20)->getContent());
        $before = Machine::count();
        $this->actingAs($svc)->post('/service/reports', ['kind' => 'pm', 'client_machine' => '1', 'client_model' => 'JLG R4045', 'client_serial_no' => 'SN-777',
            'client_type' => 'scissor_lift', 'power_type' => 'DC', 'report_date' => now()->format('Y-m-d\TH:i'), 'hourmeter' => '820',
            'inspection_type' => $interval, 'customer' => 'Client Sdn Bhd', 'ans' => $this->allPass('scissor_lift', 'pm', $interval, 'DC'), 'tire_type' => 'Solid',
            'checks' => array_fill(0, 8, 'Yes'), 'parts' => ['Battery', 'Fuel Filter'], 'inspected_by_name' => 'Zaw', 'inspected_signature' => $sig, 'action' => 'complete']);
        $r = InspectionReport::latest('id')->first();
        $this->assertSame('completed', $r->status, (string) session('error'));
        $this->assertStringStartsWith('PM-S-', $r->report_no);
        $this->assertNull($r->machine_id);
        $this->assertTrue($r->client_machine);
        $this->assertSame(['JLG R4045', 'SN-777', 'DC'], [$r->client_model, $r->client_serial_no, $r->power_type]);
        $this->assertSame($before, Machine::count());
        $this->assertSame(['Battery'], $r->parts()->all()); // no engine parts on DC
        $this->assertSame(0, DB::table('checklist_answers')->where('report_id', $r->id)->where('item', 'like', '%Fuel%')->count());
        Storage::disk('local')->assertExists('reports/'.$r->report_no.'.pdf');
        Http::assertSent(fn ($q) => str_contains(urldecode($q->url()), "name = 'Client machines'"));
        Http::assertSent(fn ($q) => ($q['name'] ?? '') === $r->report_no.' - Client JLG R4045.pdf');
        $this->actingAs($svc)->get("/service/reports/{$r->id}")->assertSee("Client's machine")->assertSee('SN-777')->assertSee('DC (battery)')->assertDontSee('Fuel Level');
        $this->actingAs($svc)->get('/service/reports?kind=pm&q=R4045')->assertSee($r->report_no)->assertSee('JLG R4045');
        $this->actingAs($svc)->get("/service/reports/{$r->id}/pdf")->assertOk();

        // A client draft can be resumed and its photos go to the client folder.
        $this->actingAs($svc)->post('/service/reports', ['kind' => 'receiving', 'client_machine' => '1', 'client_model' => 'Z-45/25J', 'client_serial_no' => 'Z1',
            'client_type' => 'boom_lift', 'power_type' => 'RT', 'report_date' => now()->format('Y-m-d\TH:i'), 'inspected_by_name' => 'Zaw', 'action' => 'draft']);
        $d = InspectionReport::latest('id')->first();
        $this->assertSame('RT', $d->boom_type);
        $this->actingAs($svc)->get("/service/reports/{$d->id}/edit")->assertOk()->assertSee("Client's machine")->assertSee('value="Z1"', false);
        $this->actingAs($svc)->post("/service/reports/{$d->id}/photos", ['slot' => 'A1', 'photo' => UploadedFile::fake()->image('t.jpg', 50, 40)], ['Accept' => 'application/json'])->assertOk();
        Cache::forget('drive_access_token');
    }

    /** A completed report as the Glide import left it (updated_at empty), with the given answers. */
    private function glideReport(array $fields, array $answers): InspectionReport
    {
        $r = InspectionReport::create($fields + ['report_no' => 'PM-X-'.random_int(100000, 999999), 'machine_id' => $this->machine($fields['machine_type'])->id,
            'kind' => 'pm', 'status' => 'completed', 'completed_at' => '2026-05-01 10:00', 'report_date' => '2026-05-01 10:00', 'hourmeter' => 100]);
        foreach ($answers as [$section, $item, $result]) {
            DB::table('checklist_answers')->insert(['report_id' => $r->id, 'section' => $section, 'item' => $item, 'result' => $result]);
        }

        return $r->fresh();
    }

    /** item label => printed result, from the page the PDF is made from. */
    private function printed(InspectionReport $r): array
    {
        $out = [];
        \Illuminate\Support\Facades\View::composer('pdf.report', function ($v) use (&$out) {
            $out = $v->getData()['results'];
        });
        \App\Support\ReportPdf::html($r);

        return $out;
    }

    public function test_glide_report_without_pdf_opens_one_made_from_its_answers(): void
    {
        $r = $this->glideReport(['machine_type' => 'scissor_lift', 'inspection_type' => 'Daily / Every 8 Hours'],
            [['pre_operational', 'Nuts, bolts, fasteners : Component damage, improper installation', 'pass'], ['service_maintenance', 'Inspect Batteries', 'fail']]);
        $user = $this->person('service');
        $url = route('service.reports.pdf', $r);
        $this->actingAs($user)->get(route('service.reports.show', $r))->assertOk()->assertSee($url)->assertSee('Open PDF');
        $this->get(route('fleet.show', $r->machine))->assertOk()->assertSee($url);
        $this->assertStringStartsWith('%PDF', $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent());
        $this->assertNull($r->fresh()->pdf_file);

        // A report with a Glide PDF still opens that one; a draft and an "other" machine have no button.
        $r->update(['glide_row_id' => 'g'.$r->id, 'pdf_url' => 'https://drive.google.com/file/d/ABCDEFGHIJ1234567890/view']);
        $this->get($url)->assertRedirect('https://drive.google.com/file/d/ABCDEFGHIJ1234567890/view');
        $this->assertNull((new InspectionReport(['machine_type' => 'scissor_lift', 'status' => 'draft']))->pdfLink());
        $this->assertNull((new InspectionReport(['machine_type' => 'other', 'status' => 'completed']))->pdfLink());
    }

    public function test_glide_report_pdf_drops_and_moves_no_answer(): void
    {
        $engine = 'Engine : Oil leak, oil level, radiator fluid level, drive motors, fuel, fasteners, exhaust, air filter, etc';
        $r = $this->glideReport(['machine_type' => 'boom_lift', 'boom_type' => 'DC', 'inspection_type' => 'Semi-Annually / Every 500 Hours'], [
            ['pre_operational', $engine, 'fail'],                                          // engine item on a DC boom
            ['service_maintenance', 'Perform Engine Maintenance', 'pass'],                 // annual item answered at 500 h
            ['function_test', 'Test Emergency Stop', 'pass'],                              // same answer on both panels
            ['function_test', 'Platform Control: Test Emergency Controls', 'na'],          // platform only
        ]);
        $p = $this->printed($r);
        $this->assertSame('✕', $p['pre_operational'][$engine]);
        $this->assertSame('✓', $p['service_maintenance']['Perform Engine Maintenance']);
        $this->assertSame('-', $p['service_maintenance']['Check Boom Wear Pads']);
        $this->assertSame('✓', $p['function_test']['Ground Control: Test Emergency Stop']);
        $this->assertSame('✓', $p['function_test']['Platform Control: Test Emergency Stop']);
        $this->assertSame('-', $p['function_test']['Ground Control: Test Emergency Controls']);
        $this->assertSame('NA', $p['function_test']['Platform Control: Test Emergency Controls']);
        $this->actingAs($this->person('service'))->get(route('service.reports.show', $r))->assertOk()->assertSee('Perform Engine Maintenance');
    }

    public function test_glide_report_without_answers_says_so_and_prints_its_own_pma_date(): void
    {
        $r = $this->glideReport(['machine_type' => 'scissor_lift', 'pma_expiry' => '2024-07-11'], []);
        $html = \App\Support\ReportPdf::html($r);
        $this->assertStringContainsString('were not in the records taken over', $html);
        $this->assertStringNotContainsString('TYPE OF INSPECTION', $html);
        $this->assertStringContainsString('11/07/2024', $html);
        $this->assertStringNotContainsString($r->machine->pma_expiry->format('d/m/Y'), $html);
    }

    public function test_photo_that_cannot_be_loaded_is_not_shown_as_blank(): void
    {
        Http::fake(['*good*' => Http::response(UploadedFile::fake()->image('p.jpg', 40, 30)->getContent()), '*' => Http::response('', 500)]);
        $r = $this->glideReport(['machine_type' => 'scissor_lift'], []);
        $r->photos()->create(['slot' => 'A1', 'source_url' => 'https://res.cloudinary.com/good.jpg']);
        $r->photos()->create(['slot' => 'A2', 'source_url' => 'https://res.cloudinary.com/gone.jpg']);
        $html = \App\Support\ReportPdf::html($r->fresh());
        $this->assertSame(1, substr_count($html, 'photo could not be loaded'));
        $this->assertStringContainsString('data:image/jpeg;base64', $html);
    }

    public function test_upload_photos_on_a_new_report_saves_the_draft_and_opens_photos(): void
    {
        $svc = $this->person('service');
        foreach (['pm', 'pdi', 'receiving', 'others'] as $kind) {
            $this->actingAs($svc)->get("/service/reports/new?kind=$kind")->assertOk()->assertDontSee('Continue to checklist')
                ->assertSeeInOrder(['value="photos">Upload Photos<', 'data-fold="photos"', 'value="draft">Save draft<', 'value="complete">Complete<'], false);
        }

        $m = $this->machine('boom_lift');
        $body = ['kind' => 'pdi', 'machine_id' => $m->id, 'report_date' => now()->format('Y-m-d\TH:i'), 'power_type' => 'RT', 'inspected_by_name' => 'Saiful'];
        $this->actingAs($svc)->post('/service/reports', $body + ['action' => 'photos'])->assertSessionHas('to_photos', true);
        $r = InspectionReport::latest('id')->first();
        $this->assertSame('draft', $r->status);
        // Saved now: the photos are open to add, so the button is gone.
        $this->actingAs($svc)->get("/service/reports/{$r->id}/edit")->assertOk()->assertDontSee('value="photos"', false)->assertSee('value="draft">Save draft<', false);
        $this->actingAs($svc)->put("/service/reports/{$r->id}", $body + ['action' => 'draft'])->assertSessionHas('to_photos', false);
    }

    public function test_client_is_own_fleet_and_locked_unless_it_is_a_clients_machine(): void
    {
        $svc = $this->person('service');
        $this->actingAs($svc)->get('/service/reports/new?kind=pm')->assertOk()->assertSee('name="customer" value="Own fleet" id="rep-customer" readonly', false);

        // Whatever is sent, a report of our own machine says Own fleet, and its draft opens locked.
        $body = ['kind' => 'pdi', 'report_date' => now()->format('Y-m-d\TH:i'), 'power_type' => 'RT', 'inspected_by_name' => 'Saiful', 'customer' => 'Typed Sdn Bhd', 'action' => 'draft'];
        $this->actingAs($svc)->post('/service/reports', $body + ['machine_id' => $this->machine('boom_lift')->id]);
        $r = InspectionReport::latest('id')->first();
        $this->assertSame('Own fleet', $r->customer);
        $this->actingAs($svc)->get("/service/reports/{$r->id}/edit")->assertSee('value="Own fleet" id="rep-customer" readonly', false);

        // Completed before and reopened: the client it was completed with stays.
        $r->update(['customer' => 'Old Client', 'completed_at' => now()]);
        $this->actingAs($svc)->get("/service/reports/{$r->id}/edit")->assertSee('value="Old Client" id="rep-customer" readonly', false);
        $this->actingAs($svc)->put("/service/reports/{$r->id}", $body);
        $this->assertSame('Old Client', $r->fresh()->customer);

        // A client's machine: typed.
        $this->actingAs($svc)->post('/service/reports', $body + ['client_machine' => '1', 'client_model' => 'Z-45', 'client_serial_no' => 'Z1', 'client_type' => 'boom_lift']);
        $c = InspectionReport::latest('id')->first();
        $this->assertSame('Typed Sdn Bhd', $c->customer);
        $this->actingAs($svc)->get("/service/reports/{$c->id}/edit")->assertSee('value="Typed Sdn Bhd" id="rep-customer" >', false);
    }
}
