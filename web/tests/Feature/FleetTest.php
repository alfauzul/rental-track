<?php

namespace Tests\Feature;

use App\Models\InspectionReport;
use App\Models\Machine;
use App\Models\Movement;
use App\Models\Staff;
use App\Support\GoogleDrive;
use App\Support\Settings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FleetTest extends TestCase
{
    use DatabaseTransactions;

    private function person(string $role): Staff
    {
        return Staff::forceCreate(['name' => 'T '.$role, 'email' => $role.uniqid().'@equip-inc.com', 'role' => $role, 'active' => true, 'must_change_password' => false]);
    }

    public function test_power_option_is_picked_and_used_on_service_reports(): void
    {
        $admin = $this->person('admin');
        $form = fn ($type, $power) => ['unit_id' => 'FP-'.$type, 'model' => 'GS-1930', 'machine_type' => $type, 'boom_type' => $power, 'ownership' => 'own_fleet', 'active' => '1'];
        $this->actingAs($admin)->get('/fleet/new')->assertOk()->assertSee('Power option')->assertDontSee('Boom type');

        $this->post('/fleet', $form('scissor_lift', 'IC'))->assertSessionHasErrors('boom_type');
        $this->post('/fleet', $form('awp', 'RT'))->assertSessionHasErrors('boom_type');
        $this->post('/fleet', $form('awp', 'AC'))->assertSessionHasNoErrors();
        $this->post('/fleet', $form('scissor_lift', 'RT'))->assertSessionHasNoErrors();
        $m = Machine::where('unit_id', 'FP-scissor_lift')->firstOrFail();
        $this->assertSame('RT', $m->boom_type);
        $this->get("/fleet/{$m->id}/edit")->assertOk()->assertSee('value="RT" checked', false);
        $this->get("/fleet/{$m->id}")->assertOk()->assertSee('Power option');

        // The one set in Fleet wins over the guess from the model; an old boom report with IC still counts as RT.
        $this->assertSame('RT', \App\Support\Checklists::guessPower('scissor_lift', 'GS-1930', 'RT'));
        $this->assertSame('DC', \App\Support\Checklists::guessPower('scissor_lift', 'GS-1930'));
        foreach (['IC', 'RT'] as $old) {
            $this->assertSame('RT', (new InspectionReport(['machine_type' => 'boom_lift', 'boom_type' => $old]))->power());
        }
    }

    public function test_fleet_list_details_add_and_edit(): void
    {
        $admin = $this->person('admin');
        $unit = 'FT-'.uniqid();

        $this->actingAs($admin)->post('/fleet', ['unit_id' => $unit, 'model' => 'GS-1930', 'machine_type' => 'scissor_lift', 'ownership' => 'own_fleet', 'in_fleet' => '1', 'active' => '1',
            'pma_no' => 'PMA-1', 'pma_expiry' => today()->addDays(10)->toDateString(), 'operator_manual_url' => 'https://example.com/m.pdf'])->assertRedirect();
        $m = Machine::where('unit_id', $unit)->firstOrFail();
        $this->assertTrue($m->in_fleet);

        $this->actingAs($admin)->get('/fleet?q='.$unit)->assertOk()->assertSee($unit)->assertSee('Rental ready')->assertSee('PMA near expiry');
        $this->actingAs($admin)->get('/fleet?tab=rented&q='.$unit)->assertOk()->assertDontSee('<strong>'.$unit.'</strong>', false);
        $this->actingAs($admin)->get('/fleet?sort=pma&dir=desc')->assertOk();
        // Own fleet by default; the toggle shows cross rent only.
        $this->actingAs($admin)->get('/fleet?owner=cross_rent&q='.$unit)->assertDontSee('<strong>'.$unit.'</strong>', false)->assertSee('cross rent machines');
        $this->actingAs($admin)->get("/fleet/{$m->id}")->assertOk()->assertSee('PMA-1')->assertSee('Operator manual')->assertSee('No rental jobs yet.');

        // Duplicate ID refused; bad link refused.
        $this->actingAs($admin)->post('/fleet', ['unit_id' => $unit, 'machine_type' => 'other', 'ownership' => 'own_fleet', 'active' => '1'])->assertSessionHasErrors('unit_id');
        $this->actingAs($admin)->put("/fleet/{$m->id}", ['unit_id' => $unit, 'machine_type' => 'scissor_lift', 'ownership' => 'cross_rent', 'active' => '1', 'operator_manual_url' => 'not a link'])->assertSessionHasErrors('operator_manual_url');
        $this->actingAs($admin)->put("/fleet/{$m->id}", ['unit_id' => $unit, 'machine_type' => 'scissor_lift', 'ownership' => 'cross_rent', 'active' => '0'])->assertRedirect("/fleet/{$m->id}");
        $m->refresh();
        $this->assertSame('cross_rent', $m->ownership);
        $this->assertFalse($m->in_fleet);
        $this->assertTrue($m->hidden);
        $this->actingAs($admin)->get('/fleet?q='.$unit)->assertDontSee('<strong>'.$unit.'</strong>', false);
        $this->actingAs($admin)->get('/fleet?owner=cross_rent&tab=inactive&q='.$unit)->assertSee('<strong>'.$unit.'</strong>', false)->assertSee('Inactive');
        $this->actingAs($admin)->get("/fleet/{$m->id}")->assertSee('Inactive (left out of availability checks)');

        // Sales: view only on master data.
        $sales = $this->person('sales');
        $this->actingAs($sales)->get('/fleet')->assertOk()->assertDontSee('+ Add machine');
        $this->actingAs($sales)->get("/fleet/{$m->id}/edit")->assertForbidden();
    }

    /** update-121: which PM was done and comes next, and the newest hourmeter reading by date (not the highest). */
    public function test_machine_page_shows_pm_types_and_latest_hourmeter(): void
    {
        $m = Machine::forceCreate(['unit_id' => 'PT-'.uniqid(), 'model' => 'GS-1930', 'machine_type' => 'scissor_lift', 'ownership' => 'own_fleet', 'in_fleet' => true, 'current_hourmeter' => 100]);
        $report = fn ($kind, $type, $at, $hours, $status = 'completed') => InspectionReport::create(['report_no' => 'PT-'.uniqid(), 'machine_id' => $m->id, 'machine_type' => 'scissor_lift',
            'kind' => $kind, 'status' => $status, 'inspection_type' => $type, 'report_date' => $at, 'hourmeter' => $hours]);
        $page = fn () => preg_replace('/\s+/', ' ', strip_tags(str_replace('<', ' <', $this->actingAs($this->person('admin'))->get("/fleet/{$m->id}")->assertOk()->assertDontSee('Run hours since PM')->getContent())));

        $this->assertStringContainsString('Latest hourmeter 100.0 hrs Open tasks', $page()); // no reading on record

        $day = fn ($n) => today()->subDays($n);
        $date = fn ($n) => $day($n)->format('j M Y');
        $report('pdi', 'Daily / Every 8 Hours', $day(400), 20209.1); // typing mistake long ago
        foreach (['First Quarterly / Every 250 Hours' => ['Quarterly', 'Semi-Annual'], 'Semi-Annually / Every 500 Hours' => ['Semi-Annual', 'Third-Quarterly'],
            'Third Quarterly / Every 750 Hours' => ['Third-Quarterly', 'Annual'], 'Annually / Every 1000 Hours' => ['Annual', 'Quarterly'],
            'Fourth Quarterly / Every 1000 Hours' => ['Annual', 'Quarterly']] as $type => [$last, $next]) {
            $pm = $report('pm', $type, $day(30), 210.5);
            $text = $page();
            $this->assertStringContainsString("Last PM {$date(30)} · {$last} · 210.5 hrs ({$pm->report_no})", $text);
            $this->assertStringContainsString('Next PM due '.$day(30)->addMonthsNoOverflow(3)->format('j M Y')." · {$next} Latest", $text);
            $this->assertStringContainsString("Latest hourmeter 210.5 hrs (last recorded on {$date(30)})", $text);
            $pm->update(['deleted_at' => now()]);
        }

        // A later MOB counts, a planned one does not; Status and Service show the same figure.
        $report('pm', 'First Quarterly / Every 250 Hours', $day(30), 210.5);
        Movement::create(['machine_id' => $m->id, 'kind' => 'mob', 'status' => 'done', 'done_at' => $day(5), 'hourmeter' => 234]);
        Movement::create(['machine_id' => $m->id, 'kind' => 'demob', 'status' => 'planned', 'planned_date' => $day(1), 'hourmeter' => 999]);
        $text = $page();
        $this->assertStringContainsString('Hourmeter 234.0 hrs Schedule', $text);
        $this->assertStringContainsString("Latest hourmeter 234.0 hrs (last recorded on {$date(5)})", $text);

        // The stored figure (fleet list, service due) follows the newest reading, also when that one is lower.
        $m->syncHourmeter();
        $this->assertSame(234.0, $m->fresh()->current_hourmeter);
        $draft = $report('receiving', null, $day(1), 230, 'draft');
        $this->actingAs($this->person('admin'))->delete(route('service.reports.destroy', $draft))->assertRedirect();
        $this->assertSame(234.0, $m->fresh()->current_hourmeter);
        $report('receiving', null, $day(1), 12.4);
        $m->fresh()->syncHourmeter();
        $this->assertSame(12.4, $m->fresh()->current_hourmeter);
    }

    /** update-122: PM shows the latest 10 PMs, however many other reports came after them; All shows every kind. */
    public function test_machine_page_switches_between_pm_and_all_reports(): void
    {
        $m = Machine::forceCreate(['unit_id' => 'SW-'.uniqid(), 'model' => 'GS-1930', 'machine_type' => 'scissor_lift', 'ownership' => 'own_fleet', 'in_fleet' => true]);
        $tag = uniqid();
        $report = fn ($no, $kind, $type, $days) => InspectionReport::create(['report_no' => "{$no}-{$tag}", 'machine_id' => $m->id, 'machine_type' => 'scissor_lift',
            'kind' => $kind, 'status' => 'completed', 'inspection_type' => $type, 'report_date' => today()->subDays($days)]);
        $report('PM', 'pm', 'First Quarterly / Every 250 Hours', 200);
        $report('OLDPM', 'others', 'Annually / Every 1000 Hours', 300);
        $report('DAILY', 'others', 'Daily / Every 8 Hours', 1);
        foreach (range(1, 10) as $i) {
            $report("PDI{$i}", $i % 2 ? 'pdi' : 'receiving', 'Daily / Every 8 Hours', 10 + $i);
        }
        $lists = $this->actingAs($this->person('admin'))->get("/fleet/{$m->id}")->assertOk()->viewData('reports');
        $this->assertSame(["PM-{$tag}", "OLDPM-{$tag}"], $lists['pm']->pluck('report_no')->all());
        $this->assertSame(["DAILY-{$tag}", ...array_map(fn ($i) => "PDI{$i}-{$tag}", range(1, 9))], $lists['all']->pluck('report_no')->all());
    }

    public function test_drive_settings_connect_and_document_upload(): void
    {
        config(['services.google.client_id' => 'cid', 'services.google.client_secret' => 'secret']);
        Cache::forget('drive_access_token');
        $admin = $this->person('admin');
        $sales = $this->person('sales');

        // Not connected: settings offer Connect; the machine form says uploads need Drive.
        $this->actingAs($admin)->get('/settings/drive')->assertOk()->assertSee('Connect Google Drive');
        $this->actingAs($sales)->get('/settings/drive')->assertForbidden();
        $m = Machine::forceCreate(['unit_id' => 'DRV-'.uniqid(), 'machine_type' => 'scissor_lift', 'ownership' => 'own_fleet', 'in_fleet' => true,
            'pma_certificate_url' => 'https://storage.googleapis.com/glide-prod.appspot.com/uploads-v2/x/pub/a.pdf']);
        $this->actingAs($admin)->get("/fleet/{$m->id}/edit")->assertOk()->assertSee('Uploads need Google Drive')->assertSee('Old link (Glide or other)');

        // Connect: state check, then the code is exchanged and the account remembered.
        $go = $this->actingAs($admin)->post('/settings/drive/connect');
        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $go->headers->get('Location'));
        parse_str(parse_url($go->headers->get('Location'), PHP_URL_QUERY), $qs);
        $this->assertSame(GoogleDrive::SCOPE.' email', $qs['scope']);
        $this->actingAs($admin)->get('/settings/drive/callback?code=x&state=wrong')->assertSessionHas('error');

        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'tok', 'refresh_token' => 'ref', 'expires_in' => 3600]),
            'www.googleapis.com/oauth2/v3/userinfo' => Http::response(['email' => 'company@example.com']),
            'www.googleapis.com/drive/v3/files*' => function ($r) {
                static $made = 0;

                return $r->method() === 'GET' ? Http::response(['files' => []]) : Http::response(['id' => ['rootF', 'machF', 'unitF'][$made++] ?? 'x']);
            },
            'www.googleapis.com/upload/drive/v3/files?uploadType=resumable' => Http::response('', 200, ['Location' => 'https://www.googleapis.com/upload/session/1']),
            'www.googleapis.com/upload/session/1' => Http::response(['id' => 'NEWFILE1234567']),
        ]);
        $go = $this->actingAs($admin)->post('/settings/drive/connect');
        parse_str(parse_url($go->headers->get('Location'), PHP_URL_QUERY), $qs);
        $this->actingAs($admin)->get('/settings/drive/callback?code=abc&state='.$qs['state'])->assertSessionHas('status', 'Google Drive connected.');
        Settings::flush();
        $this->assertSame('ref', Crypt::decryptString(Settings::get('drive_refresh_token')));
        $this->actingAs($admin)->get('/settings/drive')->assertSee('company@example.com');

        // Upload a new PMA certificate: goes to Drive, link updated, folder per machine ID.
        $this->actingAs($admin)->get("/fleet/{$m->id}/edit")->assertSee('Upload new file')->assertSee('multipart/form-data', false);
        $this->actingAs($admin)->put("/fleet/{$m->id}", ['unit_id' => $m->unit_id, 'machine_type' => 'scissor_lift', 'ownership' => 'own_fleet', 'active' => '1',
            'pma_certificate_url' => $m->pma_certificate_url,
            'pma_certificate_url_file' => UploadedFile::fake()->create('cert.pdf', 120, 'application/pdf')])->assertRedirect("/fleet/{$m->id}");
        $this->assertSame('https://drive.google.com/file/d/NEWFILE1234567/view', $m->fresh()->pma_certificate_url);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'drive/v3/files') && $r->method() === 'POST' && ($r['name'] ?? null) === $m->unit_id && ($r['parents'] ?? null) === ['machF']);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'uploadType=resumable') && str_starts_with($r['name'] ?? '', $m->unit_id.' - PMA certificate - ') && $r['parents'] === ['unitF']);
        $this->actingAs($admin)->get("/fleet/{$m->id}")->assertSee('/files/drive/NEWFILE1234567', false);

        // Wrong file type refused.
        $this->actingAs($admin)->put("/fleet/{$m->id}", ['unit_id' => $m->unit_id, 'machine_type' => 'scissor_lift', 'ownership' => 'own_fleet', 'active' => '1',
            'parts_manual_url_file' => UploadedFile::fake()->create('x.exe', 10)])->assertSessionHasErrors('parts_manual_url_file');

        $this->actingAs($admin)->post('/settings/drive/disconnect')->assertRedirect('/settings/drive');
        Settings::flush();
        $this->assertFalse(GoogleDrive::connected());
    }

    public function test_drive_files_open_through_the_app(): void
    {
        config(['services.google.client_id' => 'cid', 'services.google.client_secret' => 'secret']);
        Settings::set('drive_refresh_token', Crypt::encryptString('ref'), 'test');
        Cache::put('drive_access_token', 'tok', 600);
        Http::fake([
            'www.googleapis.com/drive/v3/files/GOODFILE12345?alt=media' => Http::response('%PDF-1.4 hello', 200, ['Content-Type' => 'application/pdf']),
            'www.googleapis.com/drive/v3/files/GOODFILE12345*' => Http::response(['name' => 'EB1 - PMA certificate.pdf', 'mimeType' => 'application/pdf', 'size' => '14']),
            'www.googleapis.com/drive/v3/files/OTHERFILE1234*' => Http::response([], 404),
        ]);
        $sales = $this->person('sales');
        $res = $this->actingAs($sales)->get('/files/drive/GOODFILE12345');
        $res->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame('%PDF-1.4 hello', $res->streamedContent());
        // A file the app can't see opens on Google Drive.
        $this->actingAs($sales)->get('/files/drive/OTHERFILE1234')->assertRedirect('https://drive.google.com/file/d/OTHERFILE1234/view');
        Cache::forget('drive_access_token');
    }
}
