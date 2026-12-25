<?php

namespace Tests\Feature;

use App\Models\Staff;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OnlineTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfSecond());
        DB::table('staff')->update(['online_until' => null]);
    }

    private function person(string $name, string $role = 'sales', array $more = []): Staff
    {
        return Staff::forceCreate($more + ['name' => $name, 'email' => uniqid().'@equip-inc.com', 'role' => $role, 'active' => true])->fresh();
    }

    public function test_opening_a_page_puts_a_person_online_for_five_minutes(): void
    {
        [$ann, $bob] = [$this->person('Ann Lee'), $this->person('Bob <Tan>')];
        $this->actingAs($ann)->get('/')->assertOk()->assertDontSee('Online now');
        $this->assertEquals(now(), $ann->fresh()->last_active_at);

        $this->actingAs($bob)->postJson('/online', ['active' => true])->assertOk()->assertJson(['count' => 2, 'ids' => [$ann->id, $bob->id]]);
        $this->get('/')->assertSee('data-online-count >2</span>', false);

        $this->travel(6)->minutes();
        // A page left open and untouched asks for the list, but does not put its reader online.
        $this->actingAs($bob->fresh())->postJson('/online', ['active' => false])->assertJsonPath('count', 0);
        $this->assertTrue($bob->fresh()->last_active_at->lt(now()->subMinutes(5)));
        $this->postJson('/online', ['active' => true])->assertJsonPath('count', 1);
    }

    public function test_written_at_most_once_a_minute(): void
    {
        $ann = $this->person('Ann Lee');
        $start = now();
        $this->actingAs($ann)->get('/');
        $this->travel(30)->seconds();
        $this->get('/');
        $this->assertEquals($start, $ann->fresh()->last_active_at);
        $this->travel(40)->seconds();
        $this->get('/');
        $this->assertEquals(now(), $ann->fresh()->last_active_at);
    }

    public function test_signing_out_or_being_made_inactive_shows_offline_and_keeps_last_active(): void
    {
        [$ann, $bob] = [$this->person('Ann Lee'), $this->person('Bob Tan')];
        $this->actingAs($ann)->get('/');
        $this->post('/logout')->assertRedirect('/login');
        $this->assertNull($ann->fresh()->online_until);
        $this->assertNotNull($ann->fresh()->last_active_at);
        $this->actingAs($bob)->postJson('/online', ['active' => true])->assertJsonPath('count', 1);

        $ann->forceFill(['online_until' => now()->addMinutes(3), 'active' => false])->save();
        $this->postJson('/online')->assertJsonPath('count', 1);
    }

    public function test_my_team_shows_phones_and_who_is_online_and_nothing_else(): void
    {
        $viewer = $this->person('Vera View', 'view_only');
        $ann = $this->person('Ann Lee', 'sales', ['phone' => '012-345 6789', 'online_until' => now()->addMinute()]);
        $bob = $this->person('Bob <Tan>', 'sales');
        $gone = $this->person('Gone Girl', 'sales', ['active' => false]);
        $members = Staff::where('active', true)->count();

        $this->actingAs($viewer)->get('/profile')->assertOk()->assertSeeTextInOrder(['My Team', "$members members, 2 online"]);
        $page = $this->get('/my-team')->assertOk()->assertSee('href="tel:0123456789"', false)->assertSee('012-345 6789')
            ->assertSeeInOrder(['Ann Lee', 'Vera View (you)', 'Bob <Tan>'])->assertDontSee('Gone Girl')->assertDontSee($ann->email)->assertDontSee('<Tan>', false);
        $this->assertMatchesRegularExpression('/data-member="'.$ann->id.'"\s+class="is-online"/', $page->getContent());
        $this->assertDoesNotMatchRegularExpression('/data-member="'.$bob->id.'"\s+class="is-online"/', $page->getContent());
    }

    public function test_only_signed_in_people_see_who_is_online(): void
    {
        $this->postJson('/online', ['active' => true])->assertUnauthorized();
        $this->get('/my-team')->assertRedirect('/login');
    }

    public function test_only_admins_get_last_active_and_sign_in_on_the_staff_page(): void
    {
        $ann = $this->person('Ann Lee', 'sales', ['last_login_at' => '2026-12-01 08:30:00', 'last_active_at' => '2026-12-20 09:15:00']);
        $row = fn ($r, $id) => collect($r->assertOk()->json())->firstWhere('id', $id);
        foreach ([['admin', true], ['accounts', false]] as [$role, $sees]) {
            $boss = $this->person('Boss '.$role, $role);
            DB::table('staff_access')->insert(['staff_id' => $boss->id, 'module' => 'hr_admin', 'level' => 'edit']);
            $list = $this->actingAs($boss)->getJson(route('hr.api', 'users_list'));
            $this->assertSame($sees ? '2026-12-20 09:15:00' : null, $row($list, $ann->id)['last_active'] ?? null);
            $this->assertSame($sees ? '2026-12-01 08:30:00' : null, $row($list, $ann->id)['last_login'] ?? null);
            $this->assertSame($sees ? false : null, $row($list, $ann->id)['online'] ?? null);
            $this->assertSame($sees ? true : null, $row($list, $boss->id)['online'] ?? null);
        }
    }
}
