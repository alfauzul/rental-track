<?php

namespace Tests\Feature;

use App\Models\Staff;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class HomeFavouritesTest extends TestCase
{
    use DatabaseTransactions;

    private function person(string $role): Staff
    {
        return Staff::forceCreate(['name' => 'Fav '.$role, 'email' => $role.uniqid().'@equip-inc.com', 'role' => $role, 'active' => true]);
    }

    public function test_home_shows_standard_set_then_own_pick_in_order(): void
    {
        $me = $this->person('admin');
        $this->actingAs($me)->get('/')->assertOk()->assertSeeInOrder(['My favourites', 'Rental', 'MOB', 'DEMOB', 'Service Call', 'Invoice', 'Schedule', 'Service', 'More']);

        $this->post('/favourites', ['keys' => ['analysis', 'fleet', 'analysis', 'nonsense', 'transfer']])->assertRedirect('/');
        $this->assertSame(['analysis', 'fleet'], json_decode($me->fresh()->home_favourites, true));
        $this->get('/')->assertSeeInOrder(['My favourites', 'Analysis', 'Fleet', 'More'])->assertDontSee('>Schedule<', false);

        $this->get('/favourites')->assertOk()->assertSee('On your Home')->assertSee('"analysis","fleet"', false);

        $this->post('/favourites', ['reset' => 1])->assertRedirect('/');
        $this->assertNull($me->fresh()->home_favourites);
    }

    public function test_can_save_none_and_at_most_eleven(): void
    {
        $me = $this->person('admin');
        $this->actingAs($me)->post('/favourites', [])->assertRedirect('/');
        $this->assertSame([], json_decode($me->fresh()->home_favourites, true));
        $this->get('/')->assertOk()->assertSee('More');

        $all = array_keys(\App\Support\Shortcuts::choices($me));
        $this->post('/favourites', ['keys' => $all]);
        $this->assertCount(11, json_decode($me->fresh()->home_favourites, true));
    }

    public function test_pm_reports_is_on_all_services(): void
    {
        $this->actingAs($this->person('service'))->get('/services')->assertOk()->assertSeeInOrder(['Service Call', '/service/reports?kind=all', 'PM Reports', 'PM due'], false);
    }

    public function test_pages_you_cannot_open_are_not_offered_or_saved(): void
    {
        $me = $this->person('view_only');
        $choices = \App\Support\Shortcuts::choices($me);
        $this->assertArrayNotHasKey('new_job', $choices, 'Add New Job needs rental edit');
        $this->actingAs($me)->post('/favourites', ['keys' => ['new_job', 'invoice']]);
        $saved = json_decode($me->fresh()->home_favourites, true);
        $this->assertNotContains('new_job', $saved);
        $this->assertSame(array_key_exists('invoice', $choices), in_array('invoice', $saved, true));
    }
}
