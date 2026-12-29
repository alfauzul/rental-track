<?php

namespace Tests\Feature;

use App\Hr\Hr;
use App\Models\Staff;
use App\Support\Settings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

/** zul 29 Dec (update-152): the attendance clock's Excel report shows next to the timesheets. */
class ClockFileTest extends TestCase
{
    use DatabaseTransactions;

    private const HEAD = ['Person Name', 'First Name', 'Last Name', 'Person ID', 'Date', 'Timesheet', 'Clock In', 'Clock Out', 'Clock Time(h)'];

    private Staff $admin;

    private Staff $worker;

    private Staff $boss;

    protected function setUp(): void
    {
        parent::setUp();
        Hr::flush();
        $this->app->useStoragePath(sys_get_temp_dir().'/rt-clock-'.uniqid());
        File::ensureDirectoryExists(storage_path('framework/views'));
        Settings::set('drive_refresh_token', null, 'test'); // files wait on the server
        $this->admin = $this->person('Clock Admin', 'staff', 'admin');
        $this->boss = $this->person('Clock Boss', 'supervisor');
        $this->worker = $this->person('Wan Clock Bin Worker', 'staff', 'service', $this->boss->id);
    }

    protected function tearDown(): void
    {
        if (str_starts_with(storage_path(), sys_get_temp_dir())) { // never the app's own storage, when setUp stopped early
            File::deleteDirectory(storage_path());
        }
        Settings::flush();
        parent::tearDown();
    }

    private function person(string $name, string $hrRole, string $role = 'service', ?int $sup = null, bool $sheets = true): Staff
    {
        $s = Staff::forceCreate(['name' => $name, 'email' => uniqid().'@equip-inc.com', 'role' => $role, 'active' => true]);
        DB::table('hr_profiles')->insert(['staff_id' => $s->id, 'role' => $hrRole, 'work_type' => 'office', 'supervisor_id' => $sup, 'needs_timesheet' => $sheets]);

        return $s->fresh();
    }

    /** @param list<array{string, string, ?string, ?string}> $rows name, date, in, out */
    private function xlsx(array $rows, array $head = self::HEAD): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'clk');
        $w = new Writer;
        $w->openToFile($path);
        $w->addRow(Row::fromValues(['Timecard Report']));
        $w->addRow(Row::fromValues($head));
        foreach ($rows as [$n, $d, $in, $out]) {
            $w->addRow(Row::fromValues([$n, '', '', 'X1', $d, 'Office', $in, $out, null]));
        }
        $w->close();

        return new UploadedFile($path, 'Timecard Report.xlsx', null, null, true);
    }

    private function upload(Staff $as, UploadedFile $file)
    {
        return $this->actingAs($as)->from('/attendance-clock')->post('/attendance-clock', ['file' => $file]);
    }

    private function day(Staff $as, string $d): array
    {
        return collect($this->actingAs($as)->getJson(route('hr.api', ['action' => 'week', 'start' => $d]))->assertOk()->json('days'))->firstWhere('date', $d);
    }

    public function test_only_admins_and_service_supervisors_upload(): void
    {
        foreach ([[$this->admin, true], [$this->boss, true], [$this->worker, false], [$this->person('Sales Boss', 'supervisor', 'sales'), false]] as [$who, $may]) {
            $this->actingAs($who)->get('/attendance-clock')->assertStatus($may ? 200 : 403);
            $page = $this->get('/hr/attendance')->assertOk();
            $may ? $page->assertSee('attendance-clock', false) : $page->assertDontSee('attendance-clock', false);
            $may ? $this->get('/services')->assertSee('Upload attendance') : $this->get('/services')->assertDontSee('Upload attendance');
        }
        $this->upload($this->worker, $this->xlsx([['Wan Clock Bin Worker', '07/12/2026', '08:30:00', null]]))->assertForbidden();
        $this->assertSame(0, DB::table('hr_clock_days')->where('user_id', $this->worker->id)->count());
    }

    public function test_file_shows_in_the_timesheet_of_people_with_the_same_full_name(): void
    {
        $office = $this->person('Office Person', 'staff', 'accounts', null, false);
        $this->upload($this->admin, $this->xlsx([
            ['WAN CLOCK  Bin Worker', '07/12/2026', '08:31:03', '17:46:27'],
            ['Wan Clock Bin Worker', '08/12/2026', '08:28:37', null],
            ['Wan Clock Bin Worker', '09/12/2026', null, null],
            ['Office Person', '07/12/2026', '09:00:00', '18:00:00'],
            ['Wan Clock', '10/12/2026', '09:00:00', '18:00:00'],
        ]))->assertRedirect('/attendance-clock');
        $this->get('/attendance-clock')->assertOk()->assertSee('Matched to a timesheet (1)')->assertSee('2 days with attendance, 1 without')
            ->assertSeeInOrder(['Submit timesheets, but not in the file', 'Clock Boss', 'In the file, but not used (2)', 'Office Person', 'Does not submit timesheets', 'Wan Clock', 'No staff member with this full name']);

        $this->assertSame(['in' => '08:31', 'out' => '17:46', 'min' => 495, 'brk' => true], $this->day($this->worker, '2026-12-07')['rec']);
        $this->assertSame(['in' => '08:28', 'out' => null, 'min' => null, 'brk' => false], $this->day($this->worker, '2026-12-08')['rec']);
        $this->assertNull($this->day($this->worker, '2026-12-09')['rec']);
        $this->assertNull($this->day($this->worker, '2026-12-10')['rec']);
        $this->assertSame(0, DB::table('hr_clock_days')->where('user_id', $office->id)->count());

        // The month list, and the supervisor's approval, show it next to the hours claimed.
        DB::table('hr_timesheets')->insert(['user_id' => $this->worker->id, 'work_date' => '2026-12-07', 'status' => 'pending', 'hours' => 8]);
        $this->assertSame(495, $this->getJson(route('hr.api', ['action' => 'sheets', 'y' => 2026, 'm' => 12]))->json('rows.0.rec.min'));
        $ts = collect($this->actingAs($this->boss)->getJson(route('hr.api', 'pending'))->assertOk()->json('ts'))->firstWhere('user_id', $this->worker->id);
        $this->assertSame('17:46', $ts['rec']['out']);
    }

    public function test_newer_file_replaces_its_days_and_keeps_the_others(): void
    {
        $n = 'Wan Clock Bin Worker';
        $this->upload($this->boss, $this->xlsx([[$n, '07/12/2026', '08:30:00', '17:30:00'], [$n, '08/12/2026', '08:30:00', null], [$n, '09/12/2026', '08:30:00', null]]));
        $this->upload($this->boss, $this->xlsx([[$n, '08/12/2026', '08:30:00', '17:00:00'], [$n, '09/12/2026', null, null]]))->assertSessionHasNoErrors();
        $this->assertSame(480, $this->day($this->worker, '2026-12-07')['rec']['min']);
        $this->assertSame(450, $this->day($this->worker, '2026-12-08')['rec']['min']);
        $this->assertNull($this->day($this->worker, '2026-12-09')['rec']);
    }

    public function test_one_hour_break_comes_off_longer_stays_only(): void
    {
        $n = 'Wan Clock Bin Worker';
        $this->upload($this->admin, $this->xlsx([[$n, '10/12/2026', '08:30:00', '17:30:00'], [$n, '11/12/2026', '08:30:00', '13:31:00'], [$n, '12/12/2026', '08:30:00', '12:30:00'], [$n, '13/12/2026', '20:00:00', '04:00:00']]));
        foreach (['2026-12-10' => [480, true], '2026-12-11' => [241, true], '2026-12-12' => [240, false], '2026-12-13' => [420, true]] as $d => [$min, $brk]) {
            $rec = $this->day($this->worker, $d)['rec'];
            $this->assertSame([$min, $brk], [$rec['min'], $rec['brk']], $d);
        }
    }

    public function test_no_day_is_kept_twice(): void
    {
        $n = 'Wan Clock Bin Worker';
        $rows = [[$n, '07/12/2026', '08:30:00', '17:30:00'], [$n, '07/12/2026', '08:30:00', '17:30:00'], ['WAN CLOCK BIN WORKER', '08/12/2026', '08:40:00', null], [$n, '08/12/2026', '08:30:00', '17:00:00']];
        $this->upload($this->admin, $this->xlsx($rows))->assertSessionHasNoErrors();
        $this->upload($this->admin, $this->xlsx($rows))->assertSessionHasNoErrors(); // the same file again
        $this->upload($this->boss, $this->xlsx([[$n, '08/12/2026', '08:30:00', '17:00:00'], [$n, '09/12/2026', '08:30:00', '17:00:00']]))->assertSessionHasNoErrors(); // dates overlap
        $this->assertSame(['2026-12-07', '2026-12-08', '2026-12-09'], DB::table('hr_clock_days')->where('user_id', $this->worker->id)->orderBy('work_date')->pluck('work_date')->all());
        $this->assertSame(['in' => '08:30', 'out' => '17:00', 'min' => 450, 'brk' => true], $this->day($this->worker, '2026-12-08')['rec']);
    }

    public function test_wrong_files_are_refused_and_save_nothing(): void
    {
        $n = 'Wan Clock Bin Worker';
        $before = DB::table('hr_clock_uploads')->count();
        $bad = [
            [$this->xlsx([[$n, '07/12/2026', '08:30:00', null]], ['Name', 'Day']), 'not a Timecard Report'],
            [$this->xlsx([]), 'no attendance rows'],
            [$this->xlsx([[$n, '07/12/2026', '08:30:00', null], [$n, '31/31/2026', '08:30:00', null]]), 'not a date'],
            [$this->xlsx([[$n, '07/12/2026', 'soon', null]]), 'not a time'],
            [UploadedFile::fake()->createWithContent('x.xlsx', 'hello'), 'could not be read'],
            [UploadedFile::fake()->createWithContent('x.pdf', 'hello'), '.xlsx'],
        ];
        foreach ($bad as [$file, $message]) {
            $this->upload($this->admin, $file)->assertSessionHasErrors('file');
            $this->assertStringContainsString($message, session('errors')->first('file'));
        }
        $this->assertSame($before, DB::table('hr_clock_uploads')->count());
        $this->assertSame([], glob(storage_path('app/hr/clock/*')));
    }

    public function test_file_waits_on_the_server_until_drive_takes_it(): void
    {
        $this->upload($this->admin, $this->xlsx([['Wan Clock Bin Worker', '07/12/2026', '08:30:00', null]]));
        $row = DB::table('hr_clock_uploads')->orderByDesc('id')->first();
        $this->assertStringStartsWith('local:clock/', $row->file);
        $this->assertContains($row->id, \App\Support\ServerFiles::waiting()['clock']);
    }
}
