<?php

namespace Tests\Feature;

use App\Models\InspectionReport;
use App\Models\Machine;
use App\Models\Movement;
use App\Models\Photo;
use App\Models\Staff;
use App\Support\Checklists;
use App\Support\Readiness;
use App\Support\ReportPdf;
use App\Support\ServerFiles;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** A completed PM also makes the machine's PDI (update-141). */
class PmPdiTest extends TestCase
{
    use DatabaseTransactions;

    private const INTERVAL = 'Annually / Every 1000 Hours';

    private function person(string $role): Staff
    {
        return Staff::forceCreate(['name' => 'T '.$role.uniqid(), 'email' => $role.uniqid().'@equip-inc.com', 'role' => $role, 'active' => true, 'must_change_password' => false]);
    }

    private function machine(string $type = 'boom_lift', string $model = 'Z-60/34'): Machine
    {
        return Machine::forceCreate(['unit_id' => 'PP-'.uniqid(), 'model' => $model, 'machine_type' => $type, 'ownership' => 'own_fleet', 'in_fleet' => true]);
    }

    private function move(Machine $m, string $kind, $at): void
    {
        Movement::create(['machine_id' => $m->id, 'kind' => $kind, 'status' => 'done', 'planned_date' => $at, 'done_at' => $at]);
    }

    private function form(string $type, string $power, array $more = []): array
    {
        $ans = [];
        foreach (Checklists::forReport($type, 'pm', self::INTERVAL, $power) as $section => $items) {
            foreach ($items as $it) {
                if ($it['type'] !== 'tire') {
                    $ans["$section-{$it['idx']}"] = 'pass';
                }
            }
        }
        $sig = 'data:image/png;base64,'.base64_encode(UploadedFile::fake()->image('s.png', 60, 20)->getContent());

        return $more + ['kind' => 'pm', 'report_date' => now()->format('Y-m-d\TH:i'), 'hourmeter' => '1500.5', 'inspection_type' => self::INTERVAL, 'power_type' => $power,
            'ans' => ['pre_operational-3' => 'fail'] + $ans, 'tire_type' => 'Foam', 'battery_total' => '12.6', 'battery_cca' => '650', 'checks' => array_fill(0, 8, 'Yes'),
            'parts' => ['Hyd Oil'], 'category' => 'Claimable', 'damage_notes' => 'Dent on cover', 'remarks' => 'Oil topped up', 'inspected_by_name' => 'Saiful',
            'inspected_signature' => $sig, 'checked_by_name' => 'Customer', 'checked_signature' => $sig, 'action' => 'complete'];
    }

    private function pm(Staff $by, Machine $m, array $more = [], string $power = 'RT'): InspectionReport
    {
        $this->actingAs($by)->post('/service/reports', $this->form($m->machine_type, $power, $more + ['machine_id' => $m->id]));
        $pm = InspectionReport::where('machine_id', $m->id)->where('kind', 'pm')->latest('id')->first();
        $this->assertSame('completed', $pm->status, (string) session('error'));

        return $pm;
    }

    public function test_pm_makes_a_complete_pdi_and_clears_the_waiting_one(): void
    {
        Storage::fake('local');
        $svc = $this->person('service');
        foreach ([['boom_lift', 'Z-60/34', 'RT'], ['boom_lift', 'Z-45/25J DC', 'DC'], ['scissor_lift', 'GS-4047', 'DC'], ['awp', 'AWP-30S AC', 'AC']] as [$type, $model, $power]) {
            $m = $this->machine($type, $model);
            $this->move($m, 'demob', now()->subDays(2));
            InspectionReport::forceCreate(['report_no' => 'T-'.uniqid(), 'machine_id' => $m->id, 'machine_type' => $type, 'kind' => 'receiving', 'status' => 'completed', 'report_date' => now()->subDay()]);
            $this->assertSame('pdi', Readiness::of($m->id)->stage);

            $pm = $this->pm($svc, $m, [], $power);
            $pdi = $pm->combinedPdi;
            $this->assertNull(Readiness::of($m->id), 'the PDI is no longer outstanding');
            $this->assertSame(['pdi', 'completed', 'Saiful', 'Dent on cover', $power], array_values($pdi->only('kind', 'status', 'inspected_by_name', 'damage_notes', 'power_type')));
            $this->assertEquals([$pm->report_date, $type === 'awp' ? null : 1500.5, $pm->general_checks], [$pdi->report_date, $pdi->hourmeter, $pdi->general_checks]);
            $this->assertSame("This PDI was combined with PM {$pm->report_no} (Annual service).\nOil topped up", $pdi->remarks);
            $this->assertNotSame($pm->report_no, $pdi->report_no);

            // Every PDI item has the PM's answer, and nothing beyond the PDI checklist (tire type and CCA have a value).
            $got = $pdi->answers();
            $from = $pm->answers();
            foreach ($pdi->sections() as $section => $items) {
                foreach ($items as $it) {
                    $this->assertSame($from[$section][$it['key']], $got[$section][$it['key']] ?? null, "$type $section {$it['key']}");
                }
            }
            $this->assertSame(count($pdi->sections()['service_maintenance']), count($got['service_maintenance']));
            $this->assertLessThan(count($from['service_maintenance']), count($got['service_maintenance']));
            $this->assertContains('fail', array_column($got['pre_operational'], 'result'));
            $this->assertEquals($pm->batteries(), $pdi->batteries());

            // Left on the PM.
            $this->assertEmpty($pdi->parts());
            $this->assertSame([null, null, null], array_values($pdi->only('category', 'checked_by_name', 'checked_signature_url')));
            $this->assertFalse(DB::table('hr_auto_entries')->where('source', 'report')->where('source_id', $pdi->id)->exists());

            $this->get("/service/reports/{$pm->id}")->assertOk()->assertSee($pdi->report_no)->assertSee('was made from this PM');
            $this->get("/service/reports/{$pdi->id}")->assertOk()->assertSee('This PDI was combined with PM');
            $this->assertStringStartsWith('%PDF', $this->get("/service/reports/{$pdi->id}/pdf")->assertOk()->getContent());
            $this->assertStringContainsString('combined with PM '.$pm->report_no, ReportPdf::html($pdi));
            $this->assertContains($pdi->id, ServerFiles::waiting()['report'], 'the daily task sends its PDF to Drive');
        }
        $this->get('/service/reports?kind=pdi')->assertOk()->assertSee($pdi->report_no)->assertSee('Combined with PM');
    }

    public function test_no_pdi_on_site_or_for_a_clients_machine_or_other_reports(): void
    {
        Storage::fake('local');
        $svc = $this->person('service');
        $m = $this->machine();
        $this->move($m, 'demob', now()->subDays(20));
        $this->move($m, 'mob', now()->subDays(10));
        $pm = $this->pm($svc, $m);
        $this->assertNull($pm->combinedPdi);
        $this->get("/service/reports/{$pm->id}")->assertSee('out on site');
        // Back the same day, PM filed later but dated while on site: still none. A PM after the DEMOB: yes.
        $this->move($m, 'demob', now()->subHour());
        $this->assertNull($this->pm($svc, $m, ['report_date' => now()->subHours(3)->format('Y-m-d\TH:i')])->combinedPdi);
        $this->assertNotNull($this->pm($svc, $m)->combinedPdi);

        $this->actingAs($svc)->post('/service/reports', $this->form('boom_lift', 'RT', ['client_machine' => 1, 'client_type' => 'boom_lift', 'client_model' => 'X', 'client_serial_no' => 'S1']));
        $r = InspectionReport::latest('id')->first();
        $this->assertSame([true, 'completed'], [$r->client_machine, $r->status]);
        $this->assertNull($r->combinedPdi);
    }

    public function test_waiting_for_ri_keeps_waiting(): void
    {
        Storage::fake('local');
        $m = $this->machine();
        $this->move($m, 'demob', now()->subDay());
        $pm = $this->pm($this->person('service'), $m);
        $this->assertNotNull($pm->combinedPdi);
        $this->assertSame('ri', Readiness::of($m->id)->stage);
        $this->get("/service/reports/{$pm->id}")->assertSee('still needs its receiving inspection');
        $ri = InspectionReport::forceCreate(['report_no' => 'T-'.uniqid(), 'machine_id' => $m->id, 'machine_type' => 'boom_lift', 'kind' => 'receiving', 'status' => 'completed', 'report_date' => now()]);
        $this->assertNull(Readiness::of($m->id), 'RI on the day of the PM: done');
        $ri->update(['report_date' => now()->addDay()]);
        $this->assertSame('pdi', Readiness::of($m->id)->stage, 'RI after the PM: a new PDI');
    }

    public function test_pdi_follows_its_pm(): void
    {
        Storage::fake('local');
        $svc = $this->person('service');
        $admin = $this->person('admin');
        $m = $this->machine();
        $pm = $this->pm($svc, $m);
        $pdi = $pm->combinedPdi;
        $photo = Photo::create(['report_id' => $pm->id, 'slot' => 'A1', 'drive_file_id' => 'F1']);
        $this->assertSame([$photo->id], $pdi->photos()->pluck('id')->all());
        $this->assertSame([$photo->id], InspectionReport::with('photos')->find($pdi->id)->photos->pluck('id')->all());
        $this->assertSame([$photo->id], $pm->photos()->pluck('id')->all());

        // Not changed by itself.
        $this->actingAs($admin)->get("/service/reports/{$pdi->id}")->assertDontSee('Reopen</button>', false);
        $this->actingAs($admin)->post("/service/reports/{$pdi->id}/reopen")->assertNotFound();

        $this->actingAs($admin)->post("/service/reports/{$pm->id}/reopen")->assertRedirect();
        $this->assertSame('draft', $pdi->fresh()->status);
        $this->assertSame('pdi', Readiness::of($m->id)->stage);
        $this->actingAs($svc)->get("/service/reports/{$pdi->id}/edit")->assertRedirect("/service/reports/{$pm->id}/edit");
        $this->actingAs($svc)->get("/service/reports/{$pdi->id}")->assertOk()->assertSee('does not count until');
        $this->actingAs($svc)->put("/service/reports/{$pdi->id}", [])->assertForbidden();
        $this->actingAs($svc)->delete("/service/reports/{$pdi->id}")->assertForbidden();

        $this->actingAs($svc)->put("/service/reports/{$pm->id}", $this->form('boom_lift', 'RT', ['hourmeter' => '1600', 'remarks' => 'Corrected']))->assertRedirect();
        $now = $pm->fresh()->combinedPdi;
        $this->assertSame([$pdi->id, $pdi->report_no, 'completed', 1600.0], array_values($now->only('id', 'report_no', 'status', 'hourmeter')));
        $this->assertStringEndsWith('Corrected', $now->remarks);
        $this->assertSame(1, InspectionReport::where('combined_pm_id', $pm->id)->count());

        // Deleted with it.
        $this->actingAs($admin)->post("/service/reports/{$pm->id}/reopen");
        $this->actingAs($svc)->delete("/service/reports/{$pm->id}")->assertRedirect();
        $this->assertNotNull($pdi->fresh()->deleted_at);

        // A PM completed before this update gets no PDI when it is corrected.
        $old = $this->pm($svc, $m);
        $old->combinedPdi()->delete();
        $this->actingAs($admin)->post("/service/reports/{$old->id}/reopen");
        $this->actingAs($svc)->put("/service/reports/{$old->id}", $this->form('boom_lift', 'RT'));
        $this->assertSame(['completed', null], [$old->fresh()->status, $old->fresh()->combinedPdi]);
    }

    /** The PM was on the wrong machine: its PDI goes, and the right machine gets one (update-142). */
    public function test_pdi_follows_a_corrected_machine(): void
    {
        $svc = $this->person('service');
        [$a, $b] = [$this->machine(), $this->machine()];
        foreach ([$a, $b] as $m) {
            $this->move($m, 'demob', now()->subDays(2));
            InspectionReport::forceCreate(['report_no' => 'T-'.uniqid(), 'machine_id' => $m->id, 'machine_type' => 'boom_lift', 'kind' => 'receiving', 'status' => 'completed', 'report_date' => now()->subDay()]);
        }
        $pm = $this->pm($svc, $a);
        $first = $pm->combinedPdi;
        $this->assertNotNull($first);
        $this->actingAs($this->person('admin'))->post("/service/reports/{$pm->id}/reopen")->assertRedirect();
        $this->actingAs($svc)->put("/service/reports/{$pm->id}", $this->form('boom_lift', 'RT', ['machine_id' => $b->id]))->assertSessionHasNoErrors();
        $pm = InspectionReport::find($pm->id);
        $this->assertSame(['completed', $b->id], array_values($pm->only('status', 'machine_id')));
        $this->assertNotNull($first->fresh()->deleted_at);
        $this->assertSame($b->id, $pm->combinedPdi->machine_id);
        $this->assertSame('pdi', Readiness::of($a->id)->stage);
        $this->assertNull(Readiness::of($b->id));
    }
}
