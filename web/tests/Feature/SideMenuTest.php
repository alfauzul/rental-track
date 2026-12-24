<?php

namespace Tests\Feature;

use App\Models\Staff;
use App\Support\Settings;
use App\Support\SideMenu;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SideMenuTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('app_settings')->where('name', SideMenu::DEFAULT_SETTING)->delete();
        Settings::flush();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Settings::flush();
    }

    private function person(string $role): Staff
    {
        return Staff::forceCreate(['name' => 'Menu '.$role, 'email' => uniqid().'@equip-inc.com', 'role' => $role, 'active' => true])->fresh();
    }

    private function keys(Staff $s): array
    {
        return array_column(SideMenu::for($s->fresh()), 'key');
    }

    private function children(Staff $s, string $group): array
    {
        return array_column(collect(SideMenu::for($s->fresh()))->firstWhere('key', $group)['children'] ?? [], 'key');
    }

    public function test_own_menu_order_and_hidden_items(): void
    {
        $me = $this->person('admin');
        $this->assertSame(['home', 'rental', 'schedule'], array_slice($this->keys($me), 0, 3));
        $this->actingAs($me)->get('/menu')->assertOk()->assertSee('default menu set by Admin');

        $this->post('/menu', ['order' => ['fleet', 'home', 'service.due', 'service'], 'hidden' => ['mob', 'service.pma', 'nonsense']])->assertRedirect('/menu');
        $keys = $this->keys($me);
        $this->assertSame('fleet', $keys[0]);
        $this->assertNotContains('mob', $keys);
        $this->assertNotContains('service.pma', $this->children($me, 'group.service'));
        $this->assertSame('service.due', $this->children($me, 'group.service')[0]);
        $this->get('/menu')->assertOk()->assertSee('You are using your own menu');
        $this->get('/mob')->assertOk(); // hidden, not blocked

        $this->post('/menu', ['reset' => 1])->assertRedirect('/menu');
        $this->assertNull($me->fresh()->side_menu);
    }

    public function test_locked_items_stay_and_an_emptied_group_goes(): void
    {
        $me = $this->person('admin');
        $this->actingAs($me)->post('/menu', ['order' => [], 'hidden' => ['home', 'services', 'settings', 'clients', 'drivers', 'vehicles']]);
        $keys = $this->keys($me);
        foreach (SideMenu::LOCKED as $k) {
            $this->assertContains($k, $keys);
        }
        $this->assertNotContains('group.master', $keys);
        $this->get('/')->assertOk()->assertSee('Customize menu');
    }

    public function test_admin_default_reaches_everyone_without_their_own_menu(): void
    {
        $admin = $this->person('admin');
        $follows = $this->person('service');
        $own = $this->person('service');
        $this->actingAs($own)->post('/menu', ['order' => ['schedule', 'home'], 'hidden' => []]);

        $this->actingAs($admin)->get('/settings/side-menu')->assertOk()->assertSee('Default side menu')->assertSee('HR Admin');
        $this->post('/settings/side-menu', ['order' => ['mob', 'home'], 'hidden' => ['demob', 'hr.leave']])->assertRedirect('/settings/side-menu');
        $this->assertSame('mob', $this->keys($follows)[0]);
        $this->assertNotContains('demob', $this->keys($follows));
        $this->assertSame('schedule', $this->keys($own)[0]);
        $this->assertContains('demob', $this->keys($own));

        // Reset puts a person on Admin's menu, and later changes reach them.
        $this->actingAs($own)->post('/menu', ['reset' => 1]);
        $this->assertSame('mob', $this->keys($own)[0]);
        $this->actingAs($admin)->post('/settings/side-menu', ['order' => ['fleet', 'home'], 'hidden' => []]);
        $this->assertSame('fleet', $this->keys($own)[0]);
        $this->actingAs($admin)->post('/settings/side-menu', ['reset' => 1]);
        $this->assertSame('home', $this->keys($own)[0]);
    }

    public function test_saving_the_default_unchanged_keeps_following_it(): void
    {
        $me = $this->person('service');
        $order = [];
        foreach (SideMenu::editable($me) as $i) {
            array_push($order, $i['key'], ...array_column($i['children'], 'key'));
        }
        $this->actingAs($me)->post('/menu', ['order' => $order]);
        $this->assertNull($me->fresh()->side_menu);
    }

    public function test_menu_never_gives_pages_beyond_access_and_only_admin_sets_the_default(): void
    {
        $me = $this->person('service');
        $before = $this->keys($me);
        $this->assertNotContains('settings', $before);
        $this->actingAs($me)->post('/menu', ['order' => ['settings', 'analysis', 'schedule'], 'hidden' => []]);
        $this->assertEqualsCanonicalizing($before, $this->keys($me));
        $this->assertStringNotContainsString('settings', (string) $me->fresh()->side_menu);
        $this->get('/settings/side-menu')->assertForbidden();
        $this->post('/settings/side-menu', ['order' => ['mob']])->assertForbidden();
    }

    public function test_an_item_the_saved_menu_does_not_know_shows_at_its_standard_place(): void
    {
        $me = $this->person('admin');
        $me->forceFill(['side_menu' => json_encode(['order' => ['rental', 'home', 'fleet'], 'hidden' => []])])->save();
        $this->assertSame(['rental', 'schedule', 'home', 'fleet', 'mob'], array_slice($this->keys($me), 0, 5));
    }
}
