<?php

namespace Tests\Feature;

use App\Models\Staff;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** zul 19 Dec (update-51): Clear all removes only the person's own notifications. */
class NotificationsClearTest extends TestCase
{
    use DatabaseTransactions;

    public function test_clear_all_removes_only_my_notifications(): void
    {
        $mk = fn () => Staff::forceCreate(['name' => 'N '.uniqid(), 'email' => 'n'.uniqid().'@equip-inc.com', 'role' => 'sales', 'active' => true, 'must_change_password' => false]);
        [$me, $other] = [$mk(), $mk()];
        foreach ([$me, $me, $other] as $s) {
            DB::table('user_notifications')->insert(['staff_id' => $s->id, 'type' => 'rental_new', 'title' => 'Job', 'created_at' => now()]);
        }
        $this->actingAs($me)->get('/notifications')->assertOk()->assertSee('Clear all');
        $this->actingAs($me)->post('/notifications/clear-all')->assertRedirect('/notifications');
        $this->assertSame(0, DB::table('user_notifications')->where('staff_id', $me->id)->count());
        $this->assertSame(1, DB::table('user_notifications')->where('staff_id', $other->id)->count());
        $this->actingAs($me)->get('/notifications')->assertOk()->assertDontSee('>Clear all<', false);
    }
}
