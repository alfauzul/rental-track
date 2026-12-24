<?php

namespace Tests\Feature;

use App\Models\InspectionReport;
use App\Models\Machine;
use App\Models\ServiceCall;
use App\Models\Staff;
use App\Models\Vehicle;
use App\Support\GlideMove;
use App\Support\Settings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Settings > Google Drive: moving documents out of Glide's storage (update-93). */
class GlideMoveTest extends TestCase
{
    use DatabaseTransactions;

    /** Glide's storage: url => bytes. @var array<string, string> */
    private array $glide = [];

    /** What arrived on Drive: id => [name, bytes]. @var array<string, array> */
    private array $drive = [];

    private array $uploads = [];

    /** Set to answer the next upload start with this error. */
    private ?array $refuse = null;

    private bool $damage = false;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.google.client_id' => 'cid', 'services.google.client_secret' => 'secret']);
        Settings::set('drive_refresh_token', Crypt::encryptString('ref'), 'test');
        Cache::put('drive_access_token', 'tok', 600);
        DB::table('glide_files')->delete();
        Http::fake(fn ($r) => $this->answer($r));
    }

    protected function tearDown(): void
    {
        Settings::flush();
        parent::tearDown();
    }

    private function answer($r)
    {
        $u = $r->url();
        if (str_starts_with($u, GlideMove::HOST)) {
            $all = $this->glide[$u] ?? null;
            if ($all === null) {
                return Http::response('', 404);
            }
            preg_match('/(\d+)-(\d+)/', $r->header('Range')[0] ?? '0-0', $m);
            $part = substr($all, (int) $m[1], $m[2] - $m[1] + 1);

            return Http::response($part, 206, ['Content-Type' => str_ends_with($u, 'mp4') ? 'video/mp4' : 'image/png',
                'Content-Range' => "bytes $m[1]-".($m[1] + strlen($part) - 1).'/'.strlen($all),
                'x-goog-hash' => ['crc32c=AAAA', 'md5='.base64_encode(md5($all, true))]]);
        }
        if (str_contains($u, 'uploadType=resumable')) {
            if ($this->refuse) {
                return Http::response($this->refuse, 403);
            }
            $id = 'DRIVEFILE'.str_pad((string) (count($this->uploads) + 1), 4, '0', STR_PAD_LEFT);
            $this->uploads[$id] = ['name' => $r['name'], 'size' => (int) $r->header('X-Upload-Content-Length')[0], 'bytes' => ''];

            return Http::response('', 200, ['Location' => 'https://www.googleapis.com/session/'.$id]);
        }
        if (str_contains($u, '/session/')) {
            $id = basename($u);
            $up = &$this->uploads[$id];
            $up['bytes'] .= $r->body();
            if (strlen($up['bytes']) < $up['size']) {
                return Http::response('', 308, $up['bytes'] === '' ? [] : ['Range' => 'bytes=0-'.(strlen($up['bytes']) - 1)]);
            }
            $this->drive[$id] = [$up['name'], $up['bytes']];

            return Http::response(['id' => $id, 'md5Checksum' => $this->damage ? str_repeat('0', 32) : md5($up['bytes'])]);
        }
        if ($r->method() === 'GET') {
            return Http::response(['files' => []]);
        }

        return Http::response(['id' => 'folder-'.($r['name'] ?? 'x')]);
    }

    private function glideFile(string $name, string $bytes): string
    {
        $url = GlideMove::HOST.'uploads-v2/T'.uniqid().'/pub/'.$name;
        $this->glide[$url] = $bytes;

        return $url;
    }

    private function admin(string $role = 'admin'): Staff
    {
        return Staff::forceCreate(['name' => 'T '.$role, 'email' => $role.uniqid().'@equip-inc.com', 'role' => $role, 'active' => true, 'must_change_password' => false]);
    }

    public function test_moves_every_kind_of_document_and_switches_the_links(): void
    {
        $manual = $this->glideFile('manual.pdf', 'shared manual');
        $cert = $this->glideFile('cert.PDF', 'cert');
        $sig = $this->glideFile('sig.png', 'signature');
        $video = $this->glideFile('v.mp4', 'video bytes');
        $lorry = $this->glideFile('l.jpg', 'lorry');
        $photo = $this->glideFile('p.jpg', 'photo');
        $unit = 'GM-'.uniqid();
        $m = Machine::create(['unit_id' => $unit, 'model' => 'Z-45', 'machine_type' => 'boom_lift', 'pma_certificate_url' => $cert, 'operator_manual_url' => $manual]);
        $m2 = Machine::create(['unit_id' => $unit.'b', 'model' => 'Z-45', 'machine_type' => 'boom_lift', 'operator_manual_url' => $manual, 'parts_manual_url' => 'https://example.com/keep.pdf']);
        $r = InspectionReport::create(['report_no' => 'PM-T-'.uniqid(), 'machine_id' => $m->id, 'machine_type' => 'boom_lift', 'report_date' => now(),
            'inspected_signature_url' => $sig, 'checked_signature_url' => 'data:image/png;base64,AAAA', 'updated_at' => '2026-01-02 03:04:05']);
        $p = $r->photos()->create(['slot' => 'A1', 'source_url' => $photo]);
        $call = ServiceCall::create(['machine_id' => $m->id, 'issue' => 'Leak', 'reported_at' => now(), 'photo_after_url' => $video]);
        $v = Vehicle::create(['plate_no' => 'GMT '.random_int(1000, 9999), 'image_urls' => ['https://example.com/a.jpg', $lorry]]);

        $admin = $this->admin();
        // Glide's video plays on the page before the move too.
        $this->actingAs($admin)->get("/service/calls/{$call->id}")->assertSee('<video', false)->assertSee($video, false);
        $this->actingAs($admin)->get('/settings/drive')->assertOk()->assertSee('0 of 6 files moved')->assertSee('data-start', false);
        $this->actingAs($admin)->postJson('/settings/drive/glide')->assertOk()->assertJson(['total' => 6, 'moved' => 6, 'waiting' => 0, 'failed' => 0]);

        $names = array_column($this->drive, 0);
        sort($names);
        $want = ["$unit - PMA certificate.pdf", 'Z-45 - Operator manual.pdf', $r->report_no.' - Inspected by.png', $r->report_no.' - A1.jpg',
            $call->number().' - After repair.mp4', $v->plate_no.' - Photo 2.jpg'];
        sort($want);
        $this->assertSame($want, $names);
        foreach (['Machines', $unit, 'Signatures', 'Service calls', 'Vehicles', 'Manuals'] as $folder) {
            Http::assertSent(fn ($q) => $q->method() === 'POST' && ($q['name'] ?? null) === $folder);
        }

        $link = '~^https://drive\.google\.com/file/d/DRIVEFILE\d{4}/view$~';
        $m->refresh();
        $this->assertMatchesRegularExpression($link, $m->pma_certificate_url);
        $this->assertMatchesRegularExpression($link, $m->operator_manual_url);
        $this->assertSame($m->operator_manual_url, $m2->refresh()->operator_manual_url);
        $this->assertSame('https://example.com/keep.pdf', $m2->parts_manual_url);
        $r->refresh();
        $this->assertMatchesRegularExpression($link, $r->inspected_signature_url);
        $this->assertSame('data:image/png;base64,AAAA', $r->checked_signature_url);
        $this->assertSame('2026-01-02 03:04:05', $r->updated_at->format('Y-m-d H:i:s'));
        $this->assertStringContainsString('/files/drive/DRIVEFILE', $p->refresh()->url());
        $this->assertSame('https://example.com/a.jpg', $v->refresh()->image_urls[0]);
        $this->assertMatchesRegularExpression($link, $v->image_urls[1]);

        // Pages show the Drive copies through the app; the video is still a video.
        $this->actingAs($admin)->get("/service/calls/{$call->id}")->assertSee('<video', false)->assertSee('/files/drive/DRIVEFILE', false)->assertDontSee('glide-prod');
        $this->actingAs($admin)->get("/service/reports/{$r->id}")->assertOk()->assertSee('/files/drive/DRIVEFILE', false)->assertDontSee('glide-prod')->assertDontSee('drive.google.com');
        $this->actingAs($admin)->get('/settings/drive')->assertSee('All documents are on Google Drive');

        // An edit form opened before the move puts the old link back: opening the page corrects it without a second copy.
        $m->update(['pma_certificate_url' => $cert]);
        $this->actingAs($admin)->get('/settings/drive')->assertSee('All documents are on Google Drive');
        $this->assertMatchesRegularExpression($link, $m->refresh()->pma_certificate_url);
        $this->assertCount(6, $this->drive);
    }

    public function test_a_big_file_goes_in_parts_over_several_calls(): void
    {
        $bytes = random_bytes(1024).str_repeat('x', 17 * 1024 * 1024);
        $m = Machine::create(['unit_id' => 'GM-'.uniqid(), 'machine_type' => 'boom_lift', 'parts_manual_url' => $url = $this->glideFile('big.pdf', $bytes)]);
        GlideMove::collect();
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame($url, $m->refresh()->parts_manual_url); // unchanged until the whole file is there
            $this->travel(1)->seconds();
            $f = (new \ReflectionMethod(GlideMove::class, 'claim'))->invoke(null);
            (new \ReflectionMethod(GlideMove::class, 'move'))->invoke(null, $f, 0.0); // out of time after each part
        }
        $this->assertStringContainsString('drive.google.com', $m->refresh()->parts_manual_url);
        $this->assertCount(1, $this->uploads);
        $this->assertTrue(end($this->drive)[1] === $bytes);
    }

    public function test_problems_are_listed_and_never_change_a_link(): void
    {
        $gone = GlideMove::HOST.'uploads-v2/x/pub/gone.pdf';
        $m = Machine::create(['unit_id' => 'GM-'.uniqid(), 'machine_type' => 'boom_lift', 'pma_certificate_url' => $gone]);
        $admin = $this->admin();
        GlideMove::collect();
        GlideMove::work(20);
        $this->assertSame($gone, $m->refresh()->pma_certificate_url);
        $this->assertSame(1, GlideMove::stats()['failed']);
        $this->actingAs($admin)->get('/settings/drive')->assertSee('Glide no longer has this file')->assertSee('Try these again');

        // A damaged copy is refused.
        $this->glide[$gone] = 'here again';
        $this->damage = true;
        $this->actingAs($admin)->post('/settings/drive/glide/retry')->assertRedirect('/settings/drive?go=1');
        GlideMove::work(20);
        $this->assertSame($gone, $m->refresh()->pma_certificate_url);
        $this->assertStringContainsString('not the same', DB::table('glide_files')->value('error'));

        // A full Drive stops the move with a message; the file stays waiting.
        $this->damage = false;
        GlideMove::retry();
        $this->refuse = ['error' => ['errors' => [['reason' => 'storageQuotaExceeded']]]];
        $this->actingAs($admin)->postJson('/settings/drive/glide')->assertStatus(502)->assertJson(['waiting' => 1, 'message' => 'Google Drive is full. Free some space or buy more storage, then press Start again.']);
        $this->refuse = null;
        $this->actingAs($admin)->postJson('/settings/drive/glide')->assertOk()->assertJson(['moved' => 1, 'failed' => 0]);

        $this->actingAs($this->admin('service'))->postJson('/settings/drive/glide')->assertForbidden();
    }

    public function test_videos_are_sent_in_parts(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(fn ($r) => str_contains($r->url(), 'alt=media')
            ? Http::response($r->hasHeader('Range') ? 'PART' : 'WHOLE FILE', 200)
            : Http::response(['name' => 'a.mp4', 'mimeType' => 'video/mp4', 'size' => '10000000']));
        $get = fn (array $h) => $this->actingAs($this->admin('service'))->get('/files/drive/VIDEOFILE123', $h);
        $get(['Range' => 'bytes=0-1'])->assertStatus(206)->assertHeader('Content-Range', 'bytes 0-1/10000000')->assertHeader('Content-Length', '2');
        $get(['Range' => 'bytes=9000000-'])->assertStatus(206)->assertHeader('Content-Range', 'bytes 9000000-9999999/10000000');
        $get(['Range' => 'bytes=0-'])->assertStatus(206)->assertHeader('Content-Range', 'bytes 0-4194303/10000000');
        $get([])->assertStatus(200)->assertHeader('Accept-Ranges', 'bytes');
    }
}
