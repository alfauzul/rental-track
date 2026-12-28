<?php

namespace Tests\Feature;

use App\Models\InspectionReport;
use App\Models\Machine;
use App\Models\Staff;
use App\Support\HomeCards;
use App\Support\ServerFiles;
use App\Support\Settings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Files end up on Google Drive, not only on the server (update-101). */
class ServerFilesTest extends TestCase
{
    use DatabaseTransactions;

    /** Google Drive: id => name, parent, bytes, trashed. @var array<string, array> */
    private array $drive = [];

    private array $uploads = [];

    private bool $down = false;

    private bool $damage = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->useStoragePath(sys_get_temp_dir().'/rt-files-'.uniqid());
        File::ensureDirectoryExists(storage_path('framework/views'));
        Storage::fake('local');
        config(['services.google.client_id' => 'cid', 'services.google.client_secret' => 'secret']);
        DB::table('app_settings')->where('name', HomeCards::SETTING)->delete();
        foreach (['drive_root_folder', 'drive_machines_folder', 'drive_hr_folder'] as $k) {
            Settings::set($k, null, 'test');
        }
        Settings::set('drive_refresh_token', Crypt::encryptString('ref'), 'test');
        Cache::put('drive_access_token', 'tok', 600);
        Http::fake(fn ($r) => $this->answer($r));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path());
        Settings::flush();
        parent::tearDown();
    }

    private function answer($r)
    {
        $u = $r->url();
        if ($this->down) {
            return Http::response(['error' => 'backendError'], 503);
        }
        if (str_contains($u, '/upload/drive/v3/files')) {
            $this->uploads[] = ['name' => $r['name'], 'parent' => $r['parents'][0]];

            return Http::response('', 200, ['Location' => 'https://up.test/'.(count($this->uploads) - 1)]);
        }
        if (str_starts_with($u, 'https://up.test/')) {
            $this->drive[$id = 'drivefile00'.count($this->drive)] = $this->uploads[(int) substr($u, 16)] + ['bytes' => $r->body(), 'trashed' => false];

            return Http::response(['id' => $id, 'md5Checksum' => md5($r->body().($this->damage ? 'x' : ''))]);
        }
        if ($r->method() === 'PATCH') {
            $this->drive[basename(parse_url($u, PHP_URL_PATH))]['trashed'] = $r['trashed'];

            return Http::response([]);
        }
        if ($r->method() === 'POST') { // a new folder; its id is its path, so the tests can read it
            return Http::response(['id' => $r['parents'][0].'/'.$r['name']]);
        }
        if (str_contains($u, 'alt=media')) {
            return Http::response($this->drive[basename(parse_url($u, PHP_URL_PATH))]['bytes']);
        }

        return Http::response(['files' => []]);
    }

    private function person(string $role, string $name = 'Someone'): Staff
    {
        $p = Staff::forceCreate(['name' => $name, 'email' => $role.uniqid().'@equip-inc.com', 'role' => $role, 'active' => true]);
        \App\Hr\Hr::syncPeople();

        return $p;
    }

    private function askLeave(Staff $who, string $date, UploadedFile $file): object
    {
        $this->actingAs($who)->post(route('hr.api', 'leave_add'), ['type' => 'medical', 'start_date' => $date, 'end_date' => $date, 'days' => 1, 'attachment' => $file], ['Accept' => 'application/json'])->assertOk();

        return DB::table('hr_leaves')->where('user_id', $who->id)->where('start_date', $date)->first();
    }

    private function pdf(string $text = 'x'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('mc.pdf', "%PDF-1.4\n$text\n%%EOF");
    }

    private function localFiles(): array
    {
        return is_dir(storage_path('app/hr')) ? File::allFiles(storage_path('app/hr')) : [];
    }

    public function test_medical_certificate_goes_to_drive_and_stays_private(): void
    {
        $me = $this->person('service', 'Ali');
        $leave = $this->askLeave($me, '2027-03-02', $this->pdf('certificate'));
        $this->assertSame('gd:drivefile000:pdf', $leave->attachment);
        $this->assertSame([], $this->localFiles());
        $this->assertSame('root/Rental Track/HR/Leave attachments', $this->drive['drivefile000']['parent']);
        $this->assertSame("Ali 2027-03-02 (leave $leave->id).pdf", $this->drive['drivefile000']['name']);

        $res = $this->get(route('hr.attachment', $leave->id))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('certificate', $res->getContent());
        // Nobody else, and not through the general address for Drive files either.
        $this->actingAs($this->person('admin'));
        $this->get(route('hr.attachment', $leave->id))->assertForbidden();
        $this->get('/files/drive/drivefile000')->assertNotFound();
    }

    public function test_leave_is_saved_when_google_is_down_and_the_file_goes_later(): void
    {
        $me = $this->person('service');
        $this->down = true;
        $leave = $this->askLeave($me, '2027-03-02', UploadedFile::fake()->image('mc.png'));
        $this->assertStringStartsWith('local:files/', $leave->attachment);
        $this->get(route('hr.attachment', $leave->id))->assertOk()->assertHeader('Content-Type', 'image/png');
        $admin = $this->person('admin');
        $this->actingAs($admin)->get('/settings/drive')->assertOk()->assertSee('Leave attachments: 1')->assertSee('Move to Google Drive now');
        $this->post('/settings/drive/server-files')->assertRedirect('/settings/drive')->assertSessionHas('error');
        $this->assertCount(1, $this->localFiles());

        $this->down = false;
        $this->damage = true; // a bad copy never replaces the file
        ServerFiles::sendAll(20);
        $this->assertCount(1, $this->localFiles());
        $this->assertSame($leave->attachment, DB::table('hr_leaves')->where('id', $leave->id)->value('attachment'));

        $this->damage = false;
        $this->post('/settings/drive/server-files')->assertSessionHas('status', '1 file moved to Google Drive.');
        $this->assertSame([], $this->localFiles());
        $this->actingAs($me)->get(route('hr.attachment', $leave->id))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->actingAs($admin)->get('/settings/drive')->assertSee('Nothing is waiting on the server.');
        $this->actingAs($me)->post('/settings/drive/server-files')->assertForbidden();
    }

    public function test_the_daily_task_sends_what_was_on_the_server_before(): void
    {
        $me = $this->person('service');
        $put = function (string $path, string $bytes) {
            File::ensureDirectoryExists(dirname(storage_path("app/hr/$path")));
            File::put(storage_path("app/hr/$path"), $bytes);

            return "local:$path";
        };
        $lost = DB::table('hr_leaves')->insertGetId(['user_id' => $me->id, 'type' => 'medical', 'start_date' => '2026-11-01', 'end_date' => '2026-11-01', 'days' => 1, 'attachment' => 'local:files/gone.pdf']);
        $leave = DB::table('hr_leaves')->insertGetId(['user_id' => $me->id, 'type' => 'medical', 'start_date' => '2026-12-01', 'end_date' => '2026-12-01', 'days' => 1, 'attachment' => $put('files/a.jpg', 'jpg')]);
        $clock = DB::table('hr_attendance')->insertGetId(['user_id' => $me->id, 'in_at' => now(), 'in_photo' => $put('attendance/in.jpg', 'in'), 'out_photo' => $put('attendance/out.jpg', 'out')]);
        DB::table('hr_profiles')->where('staff_id', $me->id)->update(['photo' => $put('profile/p.jpg', 'face')]);
        $m = Machine::forceCreate(['unit_id' => 'T'.uniqid(), 'machine_type' => 'boom_lift']);
        $report = fn (array $a) => InspectionReport::create($a + ['machine_id' => $m->id, 'machine_type' => 'boom_lift', 'kind' => 'pdi', 'status' => 'completed', 'report_date' => now()]);
        Storage::disk('local')->put('reports/PM-B-X1.pdf', '%PDF-one');
        $r = $report(['report_no' => 'PM-B-X1', 'pdf_file' => 'reports/PM-B-X1.pdf', 'pdf_url' => 'https://app/service/reports/1/pdf']);
        $there = $report(['report_no' => 'PM-B-X2', 'pdf_file' => 'reports/PM-B-X2.pdf', 'pdf_url' => 'https://drive.google.com/file/d/ALREADYTHERE/view']);

        $this->artisan('files:to-drive')->expectsOutput('Files moved to Google Drive: 5, still on the server: 1')->assertExitCode(0);
        $this->assertSame('local:files/gone.pdf', DB::table('hr_leaves')->where('id', $lost)->value('attachment'));
        $this->assertMatchesRegularExpression('/^gd:drivefile\d+:jpg$/', DB::table('hr_leaves')->where('id', $leave)->value('attachment'));
        $row = DB::table('hr_attendance')->find($clock);
        $this->assertSame(['in', 'out'], array_map(fn ($ref) => $this->drive[substr($ref, 3)]['bytes'], [$row->in_photo, $row->out_photo]));
        $this->actingAs($me)->get(route('profile.photo'))->assertOk();
        $this->assertSame([], $this->localFiles());
        $this->assertStringStartsWith('https://drive.google.com/file/d/drivefile', $r->fresh()->pdf_url);
        $this->assertStringContainsString('ALREADYTHERE', $there->fresh()->pdf_url);
        $n = count($this->drive);
        $this->artisan('files:to-drive')->assertExitCode(0); // nothing is sent twice
        $this->assertCount($n, $this->drive);

        // The server's copy is gone: the PDF comes back from Drive.
        Storage::disk('local')->delete('reports/PM-B-X1.pdf');
        $this->assertSame('%PDF-one', $this->actingAs($this->person('admin'))->get("/service/reports/{$r->id}/pdf")->assertOk()->getContent());
        Storage::disk('local')->assertExists('reports/PM-B-X1.pdf');
    }

    public function test_home_cards_are_on_drive_and_come_back_from_there(): void
    {
        $this->actingAs($this->person('admin'));
        $this->down = true;
        $this->post('/settings/home-cards', ['file' => $this->pdf(), 'title' => 'Old memo'])->assertSessionHasNoErrors();
        $this->down = false;
        $this->post('/settings/home-cards', ['file' => $this->pdf('two'), 'title' => 'New memo'])->assertSessionHasNoErrors();
        $this->assertSame(['card' => [HomeCards::all()[1]['id']]], ServerFiles::waiting());
        ServerFiles::sendAll(20);
        [$new, $old] = HomeCards::all();
        $this->assertSame(['New memo', 'Old memo'], [$new['title'], $old['title']]);
        $this->assertSame('root/Rental Track/Home cards', $this->drive[$old['drive']]['parent']);

        File::delete(HomeCards::path($new));
        $this->get('/cards/'.$new['id'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('two', File::get(HomeCards::path($new)));
        $this->delete('/settings/home-cards/'.$new['id'])->assertRedirect();
        $this->assertTrue($this->drive[$new['drive']]['trashed']);
        $this->assertFalse($this->drive[$old['drive']]['trashed']);
    }

    public function test_a_file_on_a_home_card_goes_to_drive_too(): void
    {
        $this->actingAs($this->person('admin'));
        $this->post('/settings/home-cards', ['file' => $this->pdf(), 'title' => 'Memo'])->assertSessionHasNoErrors();
        $id = HomeCards::all()[0]['id'];
        $this->down = true;
        $this->post("/settings/home-cards/$id/file", ['attach' => $this->pdf('attached')])->assertSessionHasNoErrors();
        $this->down = false;
        $this->assertSame(['card' => [$id]], ServerFiles::waiting());
        ServerFiles::sendAll(20);
        $this->assertSame([], ServerFiles::waiting());

        $card = HomeCards::all()[0];
        $file = $card['file']['drive'];
        $this->assertNotSame($card['drive'], $file);
        $this->assertSame('root/Rental Track/Home cards', $this->drive[$file]['parent']);
        File::delete(HomeCards::filePath($card));
        $this->get("/cards/$id/file/".$card['file']['key'])->assertOk();
        $this->assertStringContainsString('attached', File::get(HomeCards::filePath($card)));

        $this->delete("/settings/home-cards/$id/file");
        $this->assertTrue($this->drive[$file]['trashed']);
        $this->assertFalse($this->drive[$card['drive']]['trashed']);
    }
}
