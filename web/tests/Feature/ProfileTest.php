<?php

namespace Tests\Feature;

use App\Models\Staff;
use App\Support\Settings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use DatabaseTransactions;

    private function person(): Staff
    {
        return Staff::forceCreate(['name' => 'Pat', 'email' => uniqid().'@equip-inc.com', 'phone' => '011', 'role' => 'sales', 'active' => true,
            'password' => 'Secret123', 'must_change_password' => false]);
    }

    private function sent(): array
    {
        return Mail::mailer()->getSymfonyTransport()->messages()->map(fn ($m) => $m->getOriginalMessage())->all();
    }

    private function link(): string
    {
        $mails = $this->sent();
        preg_match('~https?://\S+confirm-email\S+~', end($mails)->getTextBody(), $m);

        return $m[0];
    }

    public function test_phone_is_saved_and_nothing_else_slips_in(): void
    {
        $me = $this->person();
        $this->actingAs($me)->from('/profile')->post('/profile', ['phone' => '0199', 'email' => $me->email, 'role' => 'admin', 'name' => 'Boss'])->assertSessionHas('status');
        $this->assertSame(['0199', 'sales', 'Pat'], [$me->fresh()->phone, $me->fresh()->role, $me->fresh()->name]);
    }

    public function test_email_changes_only_after_it_is_confirmed(): void
    {
        $me = $this->person();
        $other = $this->person();
        $old = $me->email;
        $new = uniqid().'@example.com';
        Settings::set('invoice_monthly_to', "a@x.com; $old", 'test');
        $post = fn (array $d) => $this->actingAs($me)->from('/profile')->post('/profile', $d + ['phone' => '011']);
        $post(['email' => $new])->assertSessionHasErrors('current_password');
        $post(['email' => $new, 'current_password' => 'wrong'])->assertSessionHasErrors('current_password');
        $post(['email' => $other->email, 'current_password' => 'Secret123'])->assertSessionHasErrors('email');
        $post(['email' => 'nope', 'current_password' => 'Secret123'])->assertSessionHasErrors('email');
        $this->assertCount(0, $this->sent());

        $post(['email' => strtoupper($new), 'current_password' => 'Secret123'])->assertSessionHas('status');
        $this->assertSame($old, $me->fresh()->email);
        $url = $this->link();
        parse_str(parse_url($url, PHP_URL_QUERY), $q);
        auth()->logout(); // the link may open in another browser
        $this->get($url)->assertOk()->assertSee($new);
        $this->assertSame($old, $me->fresh()->email); // opening it is not enough
        $this->post('/confirm-email', $q)->assertRedirect('/login');
        $this->assertSame($new, $me->fresh()->email);
        $this->assertSame($old, $this->sent()[1]->getTo()[0]->getAddress());
        $this->assertSame("a@x.com; $new", Settings::get('invoice_monthly_to'));
        $this->get($url)->assertSee('no longer works');
        $this->post('/confirm-email', ['t' => 'junk'])->assertRedirect('/confirm-email');
        $this->post('/login', ['email' => $new, 'password' => 'Secret123'])->assertRedirect('/');
    }

    public function test_link_stops_after_an_hour_a_password_change_or_when_the_address_is_taken(): void
    {
        $me = $this->person();
        $new = uniqid().'@example.com';
        $this->actingAs($me)->post('/profile', ['phone' => '', 'email' => $new, 'current_password' => 'Secret123']);
        $url = $this->link();
        parse_str(parse_url($url, PHP_URL_QUERY), $q);
        $taken = Staff::forceCreate(['name' => 'T', 'email' => $new, 'role' => 'sales', 'active' => true]);
        $this->from($url)->post('/confirm-email', $q)->assertSessionHasErrors('email');
        $taken->delete();
        $was = $me->fresh()->password;
        $me->forceFill(['password' => 'Other1234'])->save();
        auth()->logout();
        $this->get($url)->assertSee('no longer works');
        DB::table('staff')->where('id', $me->id)->update(['password' => $was]);
        $this->get($url)->assertSee($new);
        $this->travel(61)->minutes();
        $this->get($url)->assertSee('no longer works');
    }

    public function test_photo_is_the_same_as_in_hr(): void
    {
        $me = $this->person();
        $im = imagecreatetruecolor(320, 320);
        ob_start();
        imagejpeg($im);
        $jpg = 'data:image/jpeg;base64,'.base64_encode(ob_get_clean());
        $this->actingAs($me)->get('/profile/photo')->assertNotFound();
        $this->postJson('/profile/photo', ['photo' => 'data:image/jpeg;base64,xxxx'])->assertStatus(422);
        $this->postJson('/profile/photo', ['photo' => $jpg])->assertOk();
        $this->get('/profile/photo')->assertOk();
        $this->actingAs($me->fresh())->get('/profile')->assertSee('/profile/photo?v=', false)->assertSee('Remove photo');
        $this->assertStringContainsString('/hr/photo/', $this->getJson(route('hr.api', 'me'))->json('photo'));
        $file = storage_path('app/hr/'.substr(DB::table('hr_profiles')->where('staff_id', $me->id)->value('photo'), 6));
        $this->assertFileExists($file);
        $this->postJson('/profile/photo', ['photo' => ''])->assertOk();
        $this->assertFileDoesNotExist($file);
        $this->get('/profile/photo')->assertNotFound();
    }
}
