<?php

namespace Tests\Feature;

use App\Models\Staff;
use App\Support\HomeCards;
use App\Support\Settings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class HomeCardsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->useStoragePath(sys_get_temp_dir().'/rt-cards-'.uniqid());
        File::ensureDirectoryExists(storage_path('framework/views'));
        DB::table('app_settings')->where('name', HomeCards::SETTING)->delete();
        Settings::flush();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path());
        Settings::flush();
        parent::tearDown();
    }

    private function person(string $role): Staff
    {
        return Staff::forceCreate(['name' => 'Card '.$role, 'email' => $role.uniqid().'@equip-inc.com', 'role' => $role, 'active' => true]);
    }

    private function pdf(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('memo.pdf', "%PDF-1.4\n%%EOF");
    }

    public function test_admin_adds_a_card_everyone_sees_it_and_admin_removes_it(): void
    {
        $admin = $this->person('admin');
        $sales = $this->person('sales');
        $this->actingAs($sales)->get('/')->assertOk()->assertDontSee('data-flash', false);

        $this->actingAs($admin)->get('/settings/home-cards')->assertOk()->assertSee('No cards yet');
        $this->post('/settings/home-cards', ['file' => UploadedFile::fake()->image('x.jpg', 500, 200), 'title' => 'Merry <Christmas>'])
            ->assertRedirect('/settings/home-cards')->assertSessionHasNoErrors();
        $this->post('/settings/home-cards', ['file' => $this->pdf(), 'title' => 'Safety memo'])->assertSessionHasNoErrors();
        [$memo, $xmas] = HomeCards::all();

        $this->actingAs($sales)->get('/')->assertOk()->assertSeeInOrder(['In service', 'Safety memo', 'Merry <Christmas>', 'Install Rental Track', 'Today for you']);
        $this->get('/cards/'.$xmas['id'])->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get('/cards/'.$memo['id'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get('/cards/nothing')->assertNotFound();

        $path = HomeCards::path($xmas);
        $this->assertFileExists($path);
        $this->actingAs($admin)->delete('/settings/home-cards/'.$xmas['id'])->assertRedirect('/settings/home-cards');
        $this->assertFileDoesNotExist($path);
        $this->delete('/settings/home-cards/'.$xmas['id'])->assertRedirect(); // pressed twice
        $this->assertSame(['Safety memo'], array_column(HomeCards::all(), 'title'));
        $this->get('/cards/'.$xmas['id'])->assertNotFound();
    }

    public function test_admin_changes_the_order(): void
    {
        $this->actingAs($this->person('admin'));
        foreach (['C', 'B', 'A'] as $title) {
            $this->post('/settings/home-cards', ['file' => $this->pdf(), 'title' => $title]);
        }
        $id = array_column(HomeCards::all(), 'id', 'title');
        $order = fn () => implode('', array_column(HomeCards::showing(), 'title'));
        $move = fn (string $t, string $to) => $this->post("/settings/home-cards/{$id[$t]}/move", ['to' => $to])->assertRedirect();
        $this->assertSame('ABC', $order());
        $move('C', 'earlier');
        $this->assertSame('ACB', $order());
        $move('A', 'later');
        $this->assertSame('CAB', $order());
        $move('C', 'earlier'); // already first
        $move('B', 'later'); // already last
        $this->assertSame('CAB', $order());
        $this->post('/settings/home-cards/gone/move', ['to' => 'later'])->assertRedirect();
        $this->post("/settings/home-cards/{$id['A']}/move", ['to' => 'x'])->assertSessionHasErrors('to');
        $this->actingAs($this->person('sales'))->post("/settings/home-cards/{$id['A']}/move", ['to' => 'later'])->assertForbidden();
        $this->assertSame('CAB', $order());
    }

    /** A real upload: the fake one takes its type from the name, not from what is inside. */
    private function upload(string $name, string $bytes): UploadedFile
    {
        File::put($tmp = storage_path(uniqid()), $bytes);

        return new UploadedFile($tmp, $name, null, null, true);
    }

    public function test_a_card_carries_a_file_to_read_or_download(): void
    {
        $admin = $this->person('admin');
        $sales = $this->person('sales');
        $this->actingAs($admin)->post('/settings/home-cards', ['file' => UploadedFile::fake()->image('x.jpg', 500, 200), 'title' => 'Closing',
            'attach' => $this->upload('Year-end memo é.pdf', "%PDF-1.4\nmemo\n%%EOF")])->assertSessionHasNoErrors();
        $card = HomeCards::all()[0];
        $this->assertSame('Year-end memo é.pdf', $card['file']['name']);
        $url = '/cards/'.$card['id'].'/file/'.$card['file']['key'];

        $this->actingAs($sales)->get('/')->assertOk()->assertSee($url)->assertSee('data-kind="pdf"', false)->assertSee('Open file');
        $this->assertStringStartsWith('inline', $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf')->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('attachment', $this->get($url.'?download=1')->assertOk()->headers->get('Content-Disposition'));
        $this->get('/cards/'.$card['id'])->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        // Replaced by a Word file: only a download, under a new address; the old file is gone.
        $old = HomeCards::filePath($card);
        $this->actingAs($admin)->post('/settings/home-cards/'.$card['id'].'/file', ['attach' => $this->upload('memo.docx', "PK\x03\x04word")])->assertSessionHasNoErrors();
        $this->assertFileDoesNotExist($old);
        $this->get($url)->assertNotFound();
        $card = HomeCards::all()[0];
        $this->assertStringStartsWith('attachment', $this->get('/cards/'.$card['id'].'/file/'.$card['file']['key'])->assertOk()->headers->get('Content-Disposition'));
        $this->get('/')->assertSee('data-kind="other"', false);

        // Taken off again: the card stays and opens itself.
        $path = HomeCards::filePath($card);
        $this->delete('/settings/home-cards/'.$card['id'].'/file')->assertRedirect();
        $this->assertFileDoesNotExist($path);
        $this->assertArrayNotHasKey('file', HomeCards::all()[0]);
        $this->get('/')->assertSee('data-flash-open="Closing"', false)->assertDontSee('data-kind', false);

        // Removing the card removes its file too.
        $this->post('/settings/home-cards/'.$card['id'].'/file', ['attach' => $this->upload('a.xlsx', "PK\x03\x04sheet")])->assertSessionHasNoErrors();
        $path = HomeCards::filePath(HomeCards::all()[0]);
        $this->assertFileExists($path);
        $this->delete('/settings/home-cards/'.$card['id']);
        $this->assertFileDoesNotExist($path);
    }

    public function test_attached_files_are_checked_and_only_admins_attach(): void
    {
        $this->actingAs($this->person('admin'))->post('/settings/home-cards', ['file' => $this->pdf(), 'title' => 'Memo']);
        $id = HomeCards::all()[0]['id'];
        foreach (['x.pdf' => '<html>', 'x.html' => '<html>', 'x.docx' => '<html>', 'x.php' => "PK\x03\x04"] as $name => $bytes) {
            $this->post("/settings/home-cards/$id/file", ['attach' => $this->upload($name, $bytes)])->assertSessionHasErrors('attach');
        }
        $this->post("/settings/home-cards/$id/file")->assertSessionHasErrors('attach');
        $this->post('/settings/home-cards/gone/file', ['attach' => $this->upload('a.xls', "\xD0\xCF\x11\xE0")])->assertSessionHas('error');
        $this->assertArrayNotHasKey('file', HomeCards::all()[0]);

        $this->actingAs($this->person('sales'))->post("/settings/home-cards/$id/file", ['attach' => $this->upload('a.xls', "\xD0\xCF\x11\xE0")])->assertForbidden();
        $this->delete("/settings/home-cards/$id/file")->assertForbidden();
        $this->get('/')->assertSee('data-kind="pdf"', false); // a PDF card opens its own PDF
        $this->assertStringContainsString('Memo.pdf', $this->get("/cards/$id?download=1")->assertOk()->headers->get('Content-Disposition'));
    }

    public function test_dates_decide_when_a_card_shows(): void
    {
        $this->actingAs($this->person('admin'));
        $this->travelTo('2026-12-24 10:00');
        $this->post('/settings/home-cards', ['file' => $this->pdf(), 'title' => 'New Year', 'from' => '2026-12-31', 'until' => '2027-01-01'])->assertSessionHasNoErrors();
        $this->post('/settings/home-cards', ['file' => $this->pdf(), 'title' => 'Last day only', 'until' => '2026-12-24'])->assertSessionHasNoErrors();
        $on = fn () => array_column(HomeCards::showing(), 'title');
        $this->assertSame(['Last day only'], $on());
        $this->get('/settings/home-cards')->assertSee('Shows from 31 Dec 2026 to 1 Jan 2027');
        $this->travelTo('2026-12-25 00:01');
        $this->assertSame([], $on());
        $this->get('/settings/home-cards')->assertSee('Ended 24 Dec 2026');
        $this->travelTo('2027-01-01 23:59');
        $this->assertSame(['New Year'], $on());
    }

    public function test_only_admins_manage_cards_and_bad_uploads_are_refused(): void
    {
        $this->get('/cards/abc')->assertRedirect('/login');
        $this->actingAs($this->person('sales'));
        $this->get('/settings/home-cards')->assertForbidden();
        $this->post('/settings/home-cards', ['file' => $this->pdf(), 'title' => 'No'])->assertForbidden();
        $this->delete('/settings/home-cards/abc')->assertForbidden();

        $this->actingAs($this->person('admin'));
        // A real upload: the fake one takes its type from the name, not from what is inside.
        File::put($tmp = storage_path('x.jpg'), '<html><script>1</script></html>');
        $html = new UploadedFile($tmp, 'x.jpg', 'image/jpeg', null, true);
        $this->post('/settings/home-cards', ['file' => $html, 'title' => 'x'])->assertSessionHasErrors('file');
        $this->post('/settings/home-cards', ['title' => 'x'])->assertSessionHasErrors('file');
        $this->post('/settings/home-cards', ['file' => $this->pdf(), 'title' => ''])->assertSessionHasErrors('title');
        $this->post('/settings/home-cards', ['file' => $this->pdf(), 'title' => 'x', 'from' => now()->addDays(3)->toDateString(), 'until' => now()->addDay()->toDateString()])->assertSessionHasErrors('until');
        $this->post('/settings/home-cards', ['file' => $this->pdf(), 'title' => 'x', 'until' => now()->subDay()->toDateString()])->assertSessionHasErrors('until');
        $this->assertSame([], HomeCards::all());
    }
}
