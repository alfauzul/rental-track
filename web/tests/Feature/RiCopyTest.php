<?php

namespace Tests\Feature;

use App\Models\InspectionReport;
use App\Models\Machine;
use App\Models\Movement;
use App\Models\Staff;
use App\Support\Checklists;
use App\Support\Settings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The RI's checklist can be copied into a PDI for some days (update-143). */
class RiCopyTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Settings::flush();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Settings::flush();
    }

    private function person(string $role): Staff
    {
        return Staff::forceCreate(['name' => 'T '.uniqid(), 'email' => uniqid().'@equip-inc.com', 'role' => $role, 'active' => true, 'must_change_password' => false]);
    }

    private function machine(string $type = 'boom_lift'): Machine
    {
        return Machine::forceCreate(['unit_id' => 'RC-'.uniqid(), 'model' => 'Z-60/34', 'machine_type' => $type, 'ownership' => 'own_fleet', 'in_fleet' => true]);
    }

    private function ri(Machine $m, $at, string $power = 'RT', array $more = []): InspectionReport
    {
        $ri = InspectionReport::forceCreate($more + ['report_no' => 'T-'.uniqid(), 'machine_id' => $m->id, 'machine_type' => $m->machine_type, 'kind' => 'receiving', 'status' => 'completed',
            'report_date' => $at, 'power_type' => $power, 'inspected_by_name' => 'Ali', 'updated_at' => now(), 'general_checks' => ['Safety Manual' => 'Yes', 'PMA Cert Available' => 'No']]);
        foreach ($ri->sections() as $section => $items) {
            foreach ($items as $it) {
                DB::table('checklist_answers')->insert(['report_id' => $ri->id, 'section' => $section, 'item' => $it['key'],
                    'result' => $it['type'] === 'tire' ? null : ($it['label'] === 'Test Horn' ? 'fail' : 'pass'), 'value' => $it['type'] === 'tire' ? 'Foam' : null]);
            }
        }
        DB::table('battery_readings')->insert([['report_id' => $ri->id, 'label' => 'Battery Total Voltage', 'voltage' => 12.6], ['report_id' => $ri->id, 'label' => 'Battery 1', 'voltage' => 12.5]]);

        return $ri;
    }

    private function ask(Machine $m, $at = null)
    {
        return $this->getJson('/service/reports/ri-checklist?'.http_build_query(['machine' => $m->id, 'date' => ($at ?? now())->format('Y-m-d\TH:i')]))->assertOk();
    }

    private function move(Machine $m, string $kind, $at): void
    {
        Movement::create(['machine_id' => $m->id, 'kind' => $kind, 'status' => 'done', 'planned_date' => $at, 'done_at' => $at]);
    }

    public function test_gives_the_whole_ri_checklist_except_what_was_not_ok(): void
    {
        $this->actingAs($this->person('service'));
        foreach (['boom_lift' => 'RT', 'scissor_lift' => 'DC', 'awp' => 'AC'] as $type => $power) {
            $m = $this->machine($type);
            $ri = $this->ri($m, now(), $power);
            $got = $this->ask($m)->json('ri');
            $want = [];
            foreach ($ri->sections() as $section => $items) {
                foreach ($items as $it) {
                    if ($it['type'] !== 'tire' && $it['label'] !== 'Test Horn') {
                        $want["ans[$section-{$it['idx']}]"] = 'pass';
                    }
                }
            }
            $want += ['checks[3]' => 'Yes'] + ($type === 'awp' ? [] : ['tire_type' => 'Foam']);
            $this->assertEquals($want, $got['radios'], $type);
            $this->assertSame($type === 'awp' ? ['PMA Cert Available'] : ['Platform Control: Test Horn', 'PMA Cert Available'], $got['again']);
            $this->assertEquals([12.6, [12.5]], [$got['total'], $got['cells']]);
            $this->assertStringContainsString($ri->report_no, $got['remark']);
        }
        $this->assertArrayHasKey('ans[service_maintenance-0]', $got['radios'], 'an AWP RI holds the daily maintenance list too');
    }

    public function test_only_within_the_days_and_not_after_a_move(): void
    {
        $this->actingAs($this->person('service'));
        $m = $this->machine();
        $this->assertSame(['ri' => null, 'why' => null], $this->ask($m)->json());
        $this->ri($m, now(), 'RT', ['status' => 'draft']);
        $this->assertNull($this->ask($m)->json('ri'), 'a draft RI is not copied');

        $m = $this->machine();
        $this->move($m, 'demob', today()->subDays(7)->setTime(16, 0));
        $this->ri($m, today()->subDays(7)->setTime(9, 0));
        $this->assertNotNull($this->ask($m)->json('ri'), 'day 7 of 7; DEMOB on the day of the RI');
        $late = $this->ask($m, now()->addDay());
        $this->assertNull($late->json('ri'));
        $this->assertStringContainsString('more than 7 days', $late->json('why'));
        $this->assertNull($this->ask($m, now()->subDays(8))->json('ri'), 'a PDI before the RI');

        $this->move($m, 'mob', today()->subDays(3));
        $this->assertStringContainsString('moved since', $this->ask($m)->json('why'));
        $this->assertNotNull($this->ask($m, now()->subDays(5))->json('ri'), 'a PDI from before the MOB, entered late');
    }

    public function test_days_are_set_in_settings_service(): void
    {
        $m = $this->machine();
        $this->ri($m, now()->subDay());
        $form = ['on' => ['demob' => 1, 'task' => 1, 'ri' => 1, 'pdi' => 1, 'pm' => 1], 'pdi_days' => 7, 'pm_months' => 3];
        $this->actingAs($this->person('admin'));
        $this->get('/settings/service')->assertOk()->assertSee('name="ri_copy_days"', false)->assertSee('value="7"', false);
        $this->post('/settings/service', $form + ['ri_copy_days' => '0'])->assertSessionHas('status', 'Saved. RI checklist can be copied to a PDI for: 7 days to same day only.');
        $this->assertStringContainsString('same day', $this->ask($m)->json('why'));
        $this->post('/settings/service', $form + ['ri_copy_days' => '1']);
        $this->assertNotNull($this->ask($m)->json('ri'));
        foreach (['', '-1', '91', 'x'] as $bad) {
            $this->post('/settings/service', $form + ['ri_copy_days' => $bad])->assertSessionHasErrors('ri_copy_days');
        }
        $this->post('/settings/service', $form)->assertSessionHasNoErrors(); // a page opened before the update
        $this->assertSame('1', Settings::get('ri_copy_days'));
    }

    public function test_only_the_pdi_form_offers_it_and_only_with_service_edit(): void
    {
        $this->actingAs($this->person('service'));
        $this->get('/service/reports/new?kind=pdi')->assertOk()->assertSee('id="ri-copy"', false);
        foreach (['pm', 'receiving', 'others'] as $kind) {
            $this->get('/service/reports/new?kind='.$kind)->assertOk()->assertDontSee('id="ri-copy"', false);
        }
        $m = $this->machine();
        $this->actingAs($this->person('sales'));
        $this->getJson('/service/reports/ri-checklist?machine='.$m->id.'&date=2026-12-29')->assertForbidden();
    }
}
