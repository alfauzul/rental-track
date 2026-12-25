<?php

namespace Tests\Feature;

use App\Backup\Backup;
use App\Backup\DatabaseDump;
use App\Backup\ExcelExport;
use App\Models\Staff;
use App\Support\Settings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

/** The daily backup on Google Drive and Settings > Backup (update-100). */
class BackupTest extends TestCase
{
    use DatabaseTransactions;

    /** Google Drive: id => name, parent, trashed, folder, bytes. @var array<string, array> */
    private array $drive = [];

    private array $uploads = [];

    /** Answers every upload start with this error. */
    private ?array $refuse = null;

    private bool $damage = false;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.google.client_id' => 'cid', 'services.google.client_secret' => 'secret']);
        Settings::set('drive_refresh_token', Crypt::encryptString('ref'), 'test');
        Settings::set('backup_status', null, 'test');
        Cache::put('drive_access_token', 'tok', 600);
        Http::fake(fn ($r) => $this->answer($r));
        $this->dir = sys_get_temp_dir().'/backup-test-'.getmypid();
        File::ensureDirectoryExists($this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        Settings::flush();
        parent::tearDown();
    }

    private function folder(string $name, ?string $parent): string
    {
        $this->drive[$id = 'f'.count($this->drive)] = ['name' => $name, 'parent' => $parent, 'trashed' => false, 'folder' => true];

        return $id;
    }

    private function answer($r)
    {
        $u = $r->url();
        if (str_starts_with($u, 'https://oauth2.googleapis.com/')) {
            return Http::response(['access_token' => 'tok']);
        }
        if (str_contains($u, '/upload/drive/v3/files')) {
            if ($this->refuse) {
                return Http::response(...$this->refuse);
            }
            $this->uploads[] = ['name' => $r['name'], 'parent' => $r['parents'][0], 'bytes' => ''];

            return Http::response('', 200, ['Location' => 'https://up.test/'.(count($this->uploads) - 1)]);
        }
        if (str_starts_with($u, 'https://up.test/')) {
            $up = &$this->uploads[(int) substr($u, 16)];
            $up['bytes'] .= $r->body();
            [$end, $size] = sscanf($r->header('Content-Range')[0], 'bytes %*d-%d/%d');
            if ($end + 1 < $size) {
                return Http::response('', 308, ['Range' => 'bytes=0-'.$end]);
            }
            $this->drive[$id = 'f'.count($this->drive)] = $up + ['trashed' => false, 'folder' => false];

            return Http::response(['id' => $id, 'md5Checksum' => md5($up['bytes'].($this->damage ? 'x' : ''))]);
        }
        if ($r->method() === 'PATCH') {
            $id = basename(parse_url($u, PHP_URL_PATH));
            $this->drive[$id] = $r->data() + $this->drive[$id];

            return Http::response(['id' => $id]);
        }
        if ($r->method() === 'POST') {
            return Http::response(['id' => $this->folder($r['name'], $r['parents'][0])]);
        }
        parse_str(parse_url($u, PHP_URL_QUERY), $q);
        preg_match("/name = '([^']*)'/", $q['q'], $name);
        preg_match("/'([^']*)' in parents/", $q['q'], $parent);
        $files = array_filter($this->drive, fn ($f) => $f['folder'] && ! $f['trashed'] && $f['parent'] === $parent[1] && (! $name || $f['name'] === $name[1]));

        return Http::response(['files' => array_map(fn ($id) => ['id' => $id, 'name' => $this->drive[$id]['name']], array_keys($files))]);
    }

    /** Names in a folder that are not in the bin. */
    private function in(string $parent): array
    {
        $names = array_column(array_filter($this->drive, fn ($f) => $f['parent'] === $parent && ! $f['trashed']), 'name');
        sort($names);

        return $names;
    }

    private function id(string $name): string
    {
        return array_key_last(array_filter($this->drive, fn ($f) => $f['name'] === $name && ! $f['trashed']));
    }

    private function admin(): Staff
    {
        return Staff::create(['name' => 'Backup Admin', 'email' => 'backup-admin@example.com', 'role' => 'admin', 'active' => true]);
    }

    public function test_keeps_the_three_newest_days(): void
    {
        foreach (['2026-12-28', '2026-12-29', '2026-12-30', '2026-12-31', '2027-01-01'] as $day) {
            $this->travelTo("$day 08:01");
            $this->artisan('backup:daily')->assertExitCode(0);
        }
        $backups = $this->id('Backups');
        $this->assertSame('Rental Track', $this->drive[$this->drive[$backups]['parent']]['name']);
        $this->assertSame(['2026-12-30', '2026-12-31', '2027-01-01'], $this->in($backups));
        $this->assertSame(['Accounts 2027-01-01.xlsx', 'Database 2027-01-01.sql.gz', 'Fleet and contacts 2027-01-01.xlsx', 'HR (private) 2027-01-01.xlsx',
            'Rental 2027-01-01.xlsx', 'Service 2027-01-01.xlsx'], $this->in($this->id('2027-01-01')));
        $this->assertSame(['2027-01-01', '2026-12-31', '2026-12-30'], Backup::status()['days']);
        $this->assertDirectoryDoesNotExist(storage_path('app/backup-tmp'));

        // A second backup on the same day replaces that day, and the task does not repeat a day by itself.
        $n = count($this->drive);
        $this->artisan('backup:daily')->assertExitCode(0);
        $this->assertCount($n, $this->drive);
        $this->artisan('backup:daily --again')->assertExitCode(0);
        $this->assertSame(['2026-12-30', '2026-12-31', '2027-01-01'], $this->in($backups));
    }

    public function test_a_failed_backup_removes_nothing(): void
    {
        foreach (['2026-12-28', '2026-12-29', '2026-12-30'] as $day) {
            $this->travelTo("$day 08:01");
            Backup::run();
        }
        $backups = $this->id('Backups');
        $this->folder('My own notes', $backups);
        $this->travelTo('2026-12-31 08:01');
        $this->refuse = [['error' => ['errors' => [['reason' => 'storageQuotaExceeded']]]], 403];
        $this->artisan('backup:daily')->assertExitCode(1);
        $this->assertSame(['2026-12-28', '2026-12-29', '2026-12-30', '2026-12-31 (not finished)', 'My own notes'], $this->in($backups));
        $this->assertStringContainsString('Google Drive is full', Backup::problem());
        $this->assertNull(Backup::warning());
        $this->travelTo('2027-01-01 08:00');
        $this->assertStringContainsString('30 Dec', Backup::warning());

        $this->refuse = null;
        Backup::run();
        $this->assertSame(['2026-12-29', '2026-12-30', '2027-01-01', 'My own notes'], $this->in($backups));
        $this->assertNull(Backup::problem());
    }

    public function test_a_damaged_copy_does_not_count(): void
    {
        \Illuminate\Support\Sleep::fake();
        $this->damage = true;
        try {
            Backup::run();
            $this->fail('A damaged copy was accepted.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('damaged', $e->getMessage());
        }
        $this->assertArrayNotHasKey('ok', Backup::status());
        $this->assertNotNull(Backup::warning());

        // The next try starts clean: every file is there once.
        $this->damage = false;
        Backup::run();
        $this->assertCount(6, $this->in($this->id(today()->toDateString())));
    }

    public function test_the_8_am_task_only_fills_in_for_the_midnight_backup(): void
    {
        $this->travelTo('2026-12-26 00:00:05');
        $this->artisan('backup:daily')->assertExitCode(0);
        $n = count($this->uploads);
        $this->travelTo('2026-12-26 08:00');
        $this->artisan('billing:daily')->assertExitCode(0);
        $this->assertCount($n, $this->uploads);

        $this->travelTo('2026-12-27 08:00'); // nothing at midnight
        $this->artisan('billing:daily')->assertExitCode(0);
        $this->assertTrue(Backup::doneToday());
    }

    public function test_only_admins_open_the_page(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->get('/')->assertOk()->assertSee('There is no backup on Google Drive yet.');
        $this->get('/settings/backup')->assertOk()->assertSee('No backup has been made yet.');
        $this->post('/settings/backup')->assertRedirect('/settings/backup?started=1');
        $this->app->terminate();
        $this->get('/settings/backup')->assertOk()->assertSee('Last good backup')->assertSee('Accounts '.today()->toDateString().'.xlsx');
        $this->get('/')->assertOk()->assertDontSee('no backup on Google Drive');

        $staff = Staff::create(['name' => 'Sales Person', 'email' => 'backup-sales@example.com', 'role' => 'sales', 'active' => true]);
        $this->actingAs($staff)->get('/settings/backup')->assertForbidden();
        $this->post('/settings/backup')->assertForbidden();
        $this->get('/')->assertOk()->assertDontSee('Open Backup');
    }

    public function test_excel_files_can_be_read_and_never_run_what_was_typed(): void
    {
        DB::table('clients')->insert(['name' => '=1+1', 'notes' => "Line one\nLine two", 'payment_term_days' => 30]);
        DB::table('clients')->insert(['name' => 'Removed client', 'deleted_at' => now()]);
        $this->admin()->forceFill(['password' => 'secret-hash'])->save();
        DB::table('rental_jobs')->insert(['id' => 90123, 'start_date' => '2026-12-01', 'end_date' => '2026-12-31', 'rental_type' => 'monthly', 'rate' => 1500]);
        $files = ExcelExport::write(DB::connection()->getPdo(), $this->dir, '2026-12-25');
        $seen = [];
        foreach ($files as $name => $path) {
            $reader = new Reader;
            $reader->open($path);
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $seen[$name][$sheet->getName()][] = $row->toArray();
                }
            }
            $reader->close();
        }
        $this->assertCount(5, $seen);
        $clients = $seen['Fleet and contacts 2026-12-25.xlsx']['Clients'];
        $row = collect($clients)->firstWhere(0, '=1+1');
        $this->assertSame(30, $row[array_search('Payment term (days)', $clients[0])]);
        $this->assertNotContains('Removed client', array_column($clients, 0));
        $this->assertContains('RJ-90123', array_column($seen['Rental 2026-12-25.xlsx']['Rental jobs'], 0));
        $zip = new \ZipArchive;
        $zip->open($files['Fleet and contacts 2026-12-25.xlsx']);
        $this->assertStringNotContainsString('<f>', $zip->getFromName('xl/worksheets/sheet3.xml'));
        $this->assertStringNotContainsString('secret-hash', json_encode($seen));
    }

    public function test_the_database_file_has_every_table_and_quotes_what_was_typed(): void
    {
        DB::table('clients')->insert(['name' => "O'Brien \\ Sons; DROP", 'notes' => "a\nb \u{1F69C}"]);
        $done = DatabaseDump::write(DB::connection()->getPdo(), $this->dir.'/db.sql.gz');
        $sql = implode('', gzfile($this->dir.'/db.sql.gz'));
        $this->assertStringContainsString("'O\\'Brien \\\\ Sons; DROP'", $sql);
        $this->assertStringContainsString("\u{1F69C}", $sql);
        $this->assertSame($done['tables'], substr_count($sql, "\nCREATE TABLE "));
        $this->assertStringNotContainsString('DEFINER', $sql);
        $this->assertGreaterThan(strpos($sql, 'CREATE VIEW `machine_status`'), strpos($sql, 'CREATE VIEW `fleet_summary`'));
    }
}
