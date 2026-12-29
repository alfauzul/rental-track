<?php

namespace Tests\Feature;

use App\Models\BackCharge;
use App\Models\Client;
use App\Models\Driver;
use App\Models\InspectionReport;
use App\Models\Machine;
use App\Models\RentalJob;
use App\Models\ServiceCall;
use App\Models\Staff;
use App\Models\Vehicle;
use App\Support\Access;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** zul 28 Dec (update-126): people see only the icons, buttons and links that their access level opens. */
class HiddenWithoutAccessTest extends TestCase
{
    use DatabaseTransactions;

    private const MODULES = ['rental', 'move', 'service', 'accounts', 'back_charge', 'master', 'reports'];

    /** @param array<string, string> $levels every module not named is None */
    private function person(array $levels, string $role = 'view_only'): Staff
    {
        $s = Staff::forceCreate(['name' => 'Hide '.uniqid(), 'email' => 'hide'.uniqid().'@equip-inc.com', 'role' => $role, 'active' => true, 'must_change_password' => false]);
        foreach (self::MODULES as $m) {
            DB::table('staff_access')->insert(['staff_id' => $s->id, 'module' => $m, 'level' => $levels[$m] ?? 'none']);
        }

        return $s;
    }

    /** Every page of the app that holds links, on records that are all tied together. */
    private function pages(): array
    {
        $tag = strtoupper(substr(uniqid(), -6));
        $m = Machine::forceCreate(['unit_id' => 'HD'.$tag, 'model' => 'HD-1', 'machine_type' => 'boom_lift', 'ownership' => 'own_fleet', 'pma_expiry' => today()->addDays(9),
            'mmhe_epass_tracked' => true, 'mmhe_epass_expiry' => today()->addDays(9)]);
        $gone = Machine::forceCreate(['unit_id' => 'HG'.$tag, 'model' => 'HD-1', 'machine_type' => 'boom_lift', 'ownership' => 'own_fleet', 'deleted_at' => now()]);
        $free = Machine::forceCreate(['unit_id' => 'HF'.$tag, 'model' => 'HD-1', 'machine_type' => 'boom_lift', 'ownership' => 'own_fleet']);
        $c = Client::forceCreate(['name' => 'Hidden client '.$tag]);
        $v = Vehicle::forceCreate(['plate_no' => 'V'.$tag]);
        $d = Driver::forceCreate(['name' => 'Driver '.$tag, 'plate_no' => $v->plate_no]);
        $job = fn (array $x) => RentalJob::forceCreate($x + ['machine_id' => $m->id, 'client_id' => $c->id, 'status' => 'confirmed', 'rental_type' => 'monthly', 'rate' => 100, 'transport' => 'delivery',
            'mmhe' => true, 'mmhe_project' => 'P', 'start_date' => today()->subDays(5), 'end_date' => today()->addDays(9)]);
        $j = $job([]);
        $next = $job(['start_date' => today()->addDays(12), 'end_date' => today()->addDays(20)]);
        $old = $job(['machine_id' => $free->id, 'start_date' => today()->subDays(40), 'end_date' => today()->subDays(30)]);
        foreach ([[$j, 'mob', 'done'], [$j, 'demob', 'planned'], [$next, 'mob', 'planned'], [$old, 'demob', 'done']] as [$x, $kind, $status]) {
            DB::table('movements')->where(['job_id' => $x->id, 'kind' => $kind])->delete();
            DB::table('movements')->insert(['job_id' => $x->id, 'machine_id' => $x->machine_id, 'kind' => $kind, 'status' => $status, 'planned_date' => today(), 'done_at' => $status === 'done' ? now() : null,
                'driver_id' => $d->id, 'driver_name' => $d->name, 'vehicle_id' => $v->id, 'vehicle_no' => $v->plate_no]);
        }
        $line = fn (array $x) => DB::table('invoice_lines')->insertGetId($x + ['job_id' => $j->id, 'client_name' => $c->name, 'machine_unit_id' => $m->unit_id, 'due_date' => today(), 'period_start' => today()->subDays(5), 'period_end' => today()->addDays(9), 'amount_to_invoice' => 100]);
        $open = $line([]);
        $issued = $line(['invoiced' => true, 'invoice_no' => 'INV'.$tag, 'invoice_date' => today(), 'invoiced_amount' => 100]);
        $cn = $line(['invoiced' => true, 'invoice_no' => 'IN2'.$tag, 'invoice_date' => today(), 'invoiced_amount' => 100, 'cn_issued' => true, 'cn_no' => 'CN'.$tag, 'cn_date' => today(), 'cn_amount' => 10]);
        $b = BackCharge::create(['job_id' => $j->id, 'client_name' => $c->name, 'machine_unit_id' => $m->unit_id, 'amount' => 5, 'issued' => false, 'created_at' => now()]);
        $call = ServiceCall::create(['job_id' => $j->id, 'machine_id' => $m->id, 'reported_at' => now(), 'reported_by' => 'x', 'issue' => 'Leak', 'closed' => false]);
        $task = DB::table('service_tasks')->insertGetId(['job_id' => $j->id, 'machine_id' => $m->id, 'item' => 'Paint', 'done' => false, 'added_at' => now()]);
        $rep = fn (string $status) => InspectionReport::forceCreate(['report_no' => 'PM-'.$status.$tag, 'kind' => 'pm', 'status' => $status, 'job_id' => $j->id, 'machine_id' => $m->id, 'machine_type' => 'boom_lift',
            'inspection_type' => 'quarterly', 'report_date' => now()]);
        $done = $rep('completed');
        $draft = $rep('draft');
        $dead = $job(['start_date' => today()->subDays(90), 'end_date' => today()->subDays(80), 'deleted_at' => now(), 'deleted_with' => ['moves' => [], 'list' => [['accounts', 'Invoice X']]]]);
        foreach (['invoice_lines', 'back_charges', 'service_calls', 'service_tasks', 'inspection_reports'] as $t) { // kept when the job was deleted
            $row = (array) DB::table($t)->where('job_id', $j->id)->orderByDesc('id')->first();
            unset($row['id']);
            DB::table($t)->insert(['job_id' => $dead->id] + (isset($row['report_no']) ? ['report_no' => 'PM-X'.$tag] : []) + $row);
        }
        $q = '?q='.$tag;

        return ['/', '/services', '/favourites', '/menu', '/profile', '/my-team', '/notifications', '/notifications/settings', "/search$q", '/settings',
            "/fleet$q", "/fleet/{$m->id}", "/fleet/{$free->id}", "/fleet/{$m->id}/edit", "/fleet/{$gone->id}", "/fleet$q&tab=deleted", '/fleet/mmhe-epass', '/fleet/depots', '/fleet/new',
            "/clients$q", "/clients/{$c->id}", "/clients/{$c->id}/edit", "/drivers$q", "/drivers/{$d->id}", "/vehicles$q", "/vehicles/{$v->id}",
            "/rental$q", "/rental$q&tab=all", "/rental/{$j->id}", "/rental/{$next->id}", "/rental/{$old->id}", "/rental/{$j->id}/edit", "/rental/{$j->id}/swap", "/rental/{$j->id}/delete", "/rental/{$dead->id}", "/rental$q&tab=deleted", '/rental/new', '/rental/new?skip=1', "/schedule$q",
            "/mmhe$q", "/mmhe/{$j->id}", '/mob', '/demob', '/mob?tab=done', '/demob?tab=done',
            "/back-charges$q", "/back-charges/{$b->id}", "/back-charges/{$b->id}/edit", "/back-charges/new?job={$j->number()}",
            "/accounts$q&jobs=all", "/accounts/{$open}", "/accounts/{$issued}", "/accounts/{$issued}/edit", "/accounts/new?job={$j->number()}", "/accounts/{$issued}/payments/new",
            "/credit-notes$q", "/accounts/{$cn}", "/credit-notes/{$cn}", "/credit-notes/{$cn}/edit", '/payments',
            '/service', "/service/calls$q", "/service/calls/{$call->id}", "/service/calls/{$call->id}/edit", '/service/calls/new', "/service/tasks$q", "/service/tasks/{$task}", '/service/tasks/new',
            '/service/due', '/service/due?tab=overdue', '/service/pma', "/service/pma$q&tab=soon", "/service/reports?kind=all&q=$tag", '/service/reports?kind=pdi', '/service/reports?kind=receiving',
            "/service/reports/{$done->id}", "/service/reports/{$draft->id}", "/service/reports/{$draft->id}/edit", '/service/new', '/service/reports/new?kind=pm',
            '/analysis', '/rates', '/hr', '/hr/leave'];
    }

    /** What the page offers that this person cannot open: links, clickable rows and forms. @return list<string> */
    private function closed(Staff $who, string $html): array
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $out = [];
        foreach ((new \DOMXPath($dom))->query('//*[@href or @data-href or @action]') as $el) {
            foreach (['href', 'data-href', 'action'] as $a) {
                $url = $el->getAttribute($a);
                if ($el->nodeName === 'link' || ! str_starts_with($url, url('/'))) {
                    continue;
                }
                $method = $a === 'action' ? strtoupper($el->getAttribute('method') ?: 'GET') : 'GET';
                foreach ($el->getElementsByTagName('input') as $i) {
                    $method = $a === 'action' && $i->getAttribute('name') === '_method' ? $i->getAttribute('value') : $method;
                }
                try {
                    $route = Route::getRoutes()->match(Request::create($url, $method));
                } catch (\Symfony\Component\HttpKernel\Exception\HttpException) {
                    continue; // a file in the public folder
                }
                if (! Access::opensRoute($who, $route)) {
                    $out[] = $a.' '.$route->getName();
                }
            }
        }

        return array_values(array_unique($out));
    }

    public function test_no_page_offers_what_the_person_cannot_open(): void
    {
        $pages = $this->pages();
        $people = ['nothing' => [], 'view all' => array_fill_keys(self::MODULES, 'view'), 'edit all' => array_fill_keys(self::MODULES, 'edit')];
        foreach (self::MODULES as $m) {
            $people["only $m view"] = [$m => 'view'];
            $people["only $m edit"] = [$m => 'edit'];
            $people["all but $m"] = array_diff_key(array_fill_keys(self::MODULES, 'edit'), [$m => 1]);
        }
        // Admins have pages of their own, such as deleting a rental job (update-149), also with levels taken away.
        $people += ['admin' => $people['edit all'], 'admin, only rental edit' => ['rental' => 'edit']];
        $bad = [];
        $opened = [];
        foreach ($people as $name => $levels) {
            $who = $this->person($levels, str_starts_with($name, 'admin') ? 'admin' : 'view_only');
            $this->actingAs($who);
            foreach ($pages as $p) {
                $res = $this->get($p);
                $this->assertContains($res->status(), [200, 302, 403], "$name $p ".($res->exception?->getMessage()));
                if ($res->status() === 200) {
                    $opened[$p] = true;
                    foreach ($this->closed($who, $res->getContent()) as $what) {
                        $bad[preg_replace('/\d{2,}/', 'N', strtok($p, '?')).'  '.$what][] = $name;
                    }
                }
            }
        }
        $this->assertSame([], array_map(fn ($n) => implode(', ', array_unique($n)), $bad));
        $this->assertSame([], array_values(array_diff($pages, array_keys($opened), ['/settings', '/hr', '/hr/leave'])), 'every page was opened by someone');
    }

    /** zul's example: without Accounts, nothing named Accounts anywhere, and nothing of it on Home, All services or the menu. */
    public function test_without_accounts_nothing_of_accounts_shows(): void
    {
        $this->actingAs($this->person(['rental' => 'edit', 'move' => 'view', 'service' => 'edit', 'back_charge' => 'view', 'master' => 'view'], 'service'));
        foreach (['/', '/services', '/favourites', '/menu', '/back-charges'] as $p) {
            $res = $this->get($p)->assertOk();
            foreach (['Accounts', 'Invoices', 'Credit Note', 'Payments', 'Rental Rate', 'Analysis'] as $word) {
                $res->assertDontSee($word);
            }
        }
        // Backcharge has its own access level, so it stays, under its own name.
        $this->get('/services')->assertSee('Back charge')->assertSee('/back-charges"', false)->assertSee('Service Call');
        $this->actingAs($this->person(['accounts' => 'view']))->get('/services')->assertSeeInOrder(['Accounts', 'Invoice', 'Credit Note', 'Payments'])->assertDontSee('Back Charge')->assertDontSee('PM due');
    }

    public function test_home_and_bottom_bar_follow_the_levels(): void
    {
        $bar = function (): array {
            preg_match('~<nav class="tabs".*?</nav>~s', $this->get('/')->assertOk()->getContent(), $nav);
            preg_match_all('~</svg>\s*(?:</span>)?\s*([A-Za-z]+)</a>~', $nav[0], $labels);

            return $labels[1];
        };
        $this->actingAs($this->person(array_fill_keys(self::MODULES, 'view')));
        $this->assertSame(['Rental', 'MOB', 'Home', 'DEMOB', 'Service'], $bar());
        $this->actingAs($this->person(['service' => 'view']));
        $this->assertSame(['MOB', 'DEMOB', 'Home', 'Service'], $bar());
        $this->get('/')->assertSee('Mobs today')->assertDontSee('Own fleet')->assertDontSee('Invoices due today');
        $this->get('/service')->assertDontSee('/service/new', false);
        $this->actingAs($this->person(['master' => 'view']));
        $this->assertSame(['Home'], $bar());
        $this->get('/')->assertSee('Own fleet')->assertDontSee('Today for you');
        $this->actingAs($this->person([]))->get('/')->assertOk()->assertSee('More')->assertDontSee('search-box', false);
    }
}
