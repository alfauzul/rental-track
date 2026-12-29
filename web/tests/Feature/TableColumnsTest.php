<?php

namespace Tests\Feature;

use App\Models\Machine;
use App\Models\Staff;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class TableColumnsTest extends TestCase
{
    use DatabaseTransactions;

    private const ALL = ['unit', 'model', 'category', 'type', 'owner', 'status', 'depot', 'hours', 'pma', 'pm'];

    private function person(string $role): Staff
    {
        return Staff::forceCreate(['name' => 'Col '.$role, 'email' => $role.uniqid().'@equip-inc.com', 'role' => $role, 'active' => true]);
    }

    /** Column keys in the table's head; every row must have as many cells. */
    private function columns(string $url = '/fleet'): array
    {
        $html = $this->get($url)->assertOk()->getContent();
        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $x = new \DOMXPath($dom);
        $keys = [];
        foreach ($x->query('//table[contains(@class,"fleet-list")]//th/a') as $a) {
            parse_str((string) parse_url($a->getAttribute('href'), PHP_URL_QUERY), $q);
            $keys[] = $q['sort'] ?? trim($a->textContent);
        }
        $rows = $x->query('//table[contains(@class,"fleet-list")]//tr[@data-href]');
        $this->assertGreaterThan(0, $rows->length);
        foreach ($rows as $row) {
            $this->assertSame(count($keys), $x->query('./td', $row)->length);
        }

        return $keys;
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['own_fleet', 'cross_rent'] as $owner) {
            Machine::forceCreate(['unit_id' => 'COL-'.$owner, 'model' => 'GS-1930', 'machine_type' => 'scissor_lift', 'ownership' => $owner, 'in_fleet' => true]);
        }
    }

    public function test_each_role_starts_with_its_own_set(): void
    {
        foreach (['admin', 'service', 'accounts'] as $role) {
            $this->actingAs($this->person($role));
            $this->assertSame(self::ALL, $this->columns(), $role);
        }
        $this->actingAs($this->person('sales'));
        $this->assertSame(['unit', 'model', 'category', 'type', 'status', 'depot', 'pma'], $this->columns());
        $this->actingAs($this->person('logistics'));
        $this->assertSame(['unit', 'model', 'status', 'depot'], $this->columns());
        $this->assertSame(['unit', 'model', 'status'], $this->columns('/fleet?owner=cross_rent'));
    }

    public function test_own_choice_is_kept_and_can_be_reset(): void
    {
        $me = $this->person('sales');
        $other = $this->person('sales');
        // Unit always stays; unknown keys are ignored; the filters of the list are kept.
        $this->actingAs($me)->from('/fleet?tab=ready&q=COL')->post('/columns/fleet', ['show' => ['pm', 'depot', 'nonsense', ['x']]])->assertRedirect('/fleet?tab=ready&q=COL');
        $this->actingAs($me->fresh());
        $this->assertSame(['unit', 'depot', 'pm'], $this->columns());
        $this->actingAs($other);
        $this->assertNotContains('pm', $this->columns());

        $this->actingAs($me->fresh())->post('/columns/fleet', []);
        $this->actingAs($me->fresh());
        $this->assertSame(['unit'], $this->columns());

        $this->post('/columns/fleet', ['standard' => 1, 'show' => ['pm']]);
        $this->assertNull($me->fresh()->table_columns);
        $this->actingAs($me->fresh());
        $this->assertSame(['unit', 'model', 'category', 'type', 'status', 'depot', 'pma'], $this->columns());
    }

    public function test_hidden_column_does_not_sort_and_unknown_or_closed_tables_are_refused(): void
    {
        $this->actingAs($this->person('sales'))->get('/fleet?sort=pm&dir=desc')->assertOk()->assertDontSee('aria-sort', false);
        $this->get('/fleet?sort=pma&dir=desc')->assertOk()->assertSee('aria-sort', false);
        $this->post('/columns/nothing', [])->assertNotFound();

        $closed = $this->person('sales');
        \DB::table('staff_access')->insert(['staff_id' => $closed->id, 'module' => 'master', 'level' => 'none']);
        $this->actingAs($closed)->post('/columns/fleet', [])->assertForbidden();
    }
}
