<?php

namespace Tests\Feature;

use App\Models\InspectionReport;
use App\Models\Machine;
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
                str_contains($u, 'upload/session/9') => Http::response(['id' => 'FILE'.strlen($r->body())]),
                str_contains($u, 'alt=media') => Http::response($jpg, 200, ['Content-Type' => 'image/jpeg']),
                $r->method() === 'GET' => Http::response(['files' => [['id' => 'folderX']]]),
                default => Http::response(['id' => 'okX']),
            };
        });
    }

    /** All visible answers for a report as the form posts them: every item ✓. */
    private function allPass(string $type, string $kind, ?string $interval): array
    {
        $ans = [];
        foreach (Checklists::forReport($type, $kind, $interval) as $section => $items) {
            foreach ($items as $i => $it) {
                if ($it['type'] !== 'tire') {
                    $ans["$section-$i"] = 'pass';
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
            'hourmeter' => '12', 'inspection_type' => 'Daily / Every 8 Hours', 'ans' => $this->allPass('awp', 'receiving', null),
            'checks' => array_fill(0, 8, 'Yes'), 'inspected_by_name' => 'Zaw', 'inspected_signature' => $sig, 'action' => 'complete']);
        $r = InspectionReport::latest('id')->first();
        $this->assertMatchesRegularExpression('/^PM-AWP-\d{4}$/', $r->report_no);
        $this->assertSame('awp', $r->machine_type);
        $this->assertSame('completed', $r->status, (string) session('error'));
        $this->assertSame(12, DB::table('checklist_answers')->where('report_id', $r->id)->where('section', 'service_maintenance')->count());
        Storage::disk('local')->assertExists('reports/'.$r->report_no.'.pdf');
        $this->actingAs($svc)->get("/service/reports/{$r->id}")->assertSee('Sequencing cables')->assertSee('Interlock system');
    }

    public function test_draft_resume_complete_and_pdf(): void
    {
        Storage::fake('local');
        $this->driveOn();
        $svc = $this->person('service');
        $m = $this->machine('boom_lift');
        $interval = 'Semi-Annually / Every 500 Hours';

        $this->actingAs($svc)->get('/service/reports/new?kind=pm')->assertOk()->assertSee('Choose the machine to see its checklist')
            ->assertSee('Grease Platform Overload Mechanism')->assertSee('Up/Down & Enable function');

        // First save: a draft with half the checklist.
        $ans = $this->allPass('boom_lift', 'pm', $interval);
        $half = array_slice($ans, 0, 10, true);
        $this->actingAs($svc)->post('/service/reports', ['kind' => 'pm', 'machine_id' => $m->id, 'report_date' => now()->format('Y-m-d\TH:i'),
            'hourmeter' => '7220.8', 'inspection_type' => $interval, 'boom_type' => 'IC', 'ans' => $half, 'tire_type' => 'Foam',
            'battery_total' => '48.8', 'battery_cca' => '650', 'battery' => ['6.1', '6.2'], 'inspected_by_name' => 'Saiful', 'action' => 'draft'])
            ->assertSessionHas('status');
        $r = InspectionReport::latest('id')->first();
        $this->assertSame('draft', $r->status);
        $this->assertSame(12, DB::table('checklist_answers')->where('report_id', $r->id)->count()); // 10 + tire + CCA
        $this->assertEquals(['Battery Total Voltage' => 48.8, 'Battery 1' => 6.1, 'Battery 2' => 6.2], $r->batteries()->map(fn ($v) => (float) $v)->all());

        // Resume: the form shows the saved answers; completing early lists what is missing.
        $this->actingAs($svc)->get("/service/reports/{$r->id}/edit")->assertOk()->assertSee($r->report_no)->assertSee('value="48.8"', false)
            ->assertSee('Add', false)->assertSee('Save draft');
        $this->actingAs($svc)->put("/service/reports/{$r->id}", ['kind' => 'pm', 'report_date' => now()->format('Y-m-d\TH:i'), 'hourmeter' => '7220.8',
            'inspection_type' => $interval, 'ans' => $half, 'tire_type' => 'Foam', 'inspected_by_name' => 'Saiful', 'action' => 'complete'])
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
            'inspection_type' => $interval, 'ans' => $ans, 'tire_type' => 'Foam', 'checks' => array_fill(0, 8, 'Yes'), 'parts' => ['V-Belt'],
            'inspected_by_name' => 'Saiful', 'inspected_signature' => $sig, 'checked_by_name' => 'Client', 'category' => 'Claimable', 'action' => 'complete'])
            ->assertRedirect("/service/reports/{$r->id}");
        $r->refresh();
        $this->assertSame('completed', $r->status);
        $this->assertNotNull($r->completed_at);
        $this->assertStringStartsWith('https://drive.google.com/file/d/FILE', $r->pdf_url);
        Storage::disk('local')->assertExists('reports/'.$r->report_no.'.pdf');
        $this->assertStringStartsWith('%PDF', Storage::disk('local')->get('reports/'.$r->report_no.'.pdf'));
        $this->actingAs($svc)->get("/service/reports/{$r->id}")->assertSee('Open PDF')->assertSee('Checklist')->assertSee('Grease Platform Overload');
        $res = $this->actingAs($svc)->get("/service/reports/{$r->id}/pdf");
        $res->assertOk()->assertHeader('Content-Type', 'application/pdf');

        // Completed: no more edits; admin can reopen.
        $this->actingAs($svc)->get("/service/reports/{$r->id}/edit")->assertRedirect("/service/reports/{$r->id}");
        $this->actingAs($svc)->post("/service/reports/{$r->id}/reopen")->assertForbidden();
        $this->actingAs($this->person('admin'))->post("/service/reports/{$r->id}/reopen")->assertRedirect("/service/reports/{$r->id}/edit");
        $this->assertSame('draft', $r->fresh()->status);
        Cache::forget('drive_access_token');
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
            'hourmeter' => '369.9', 'inspection_type' => 'Daily / Every 8 Hours', 'ans' => $ans + ['service_maintenance-0' => 'pass'], 'tire_type' => 'Solid',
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
}
