<?php

namespace App\Http\Controllers;

use App\Models\BackCharge;
use App\Models\Client;
use App\Models\InvoiceLine;
use App\Models\Machine;
use App\Models\RentalJob;
use App\Models\Staff;
use App\Support\Access;
use App\Support\Availability;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The search bar on Home (update-106): one box for machines, clients, rental jobs, invoices and backcharges.
 * Each kind shows only to people who may open its pages, so invoices need Accounts access. Every word typed must match.
 */
class SearchController extends Controller
{
    /** kind => [heading, modules that may open it] */
    public const KINDS = [
        'machines' => ['Machines', 'master'],
        'clients' => ['Clients', 'master|rental'],
        'jobs' => ['Rental jobs', 'rental'],
        'invoices' => ['Invoices', 'accounts'],
        'backcharges' => ['Backcharges', 'back_charge'],
    ];

    /** Rows per kind before "See all". */
    private const FIRST = 5;

    private const MIN = 2;

    public function __invoke(Request $request)
    {
        $q = $request->query('q');
        $q = is_string($q) ? mb_substr(trim(preg_replace('/\s+/u', ' ', $q) ?? ''), 0, 100) : '';
        $kinds = self::kindsFor($request->user());
        // ?only=jobs: every match of one kind, page by page ("See all").
        $only = is_string($request->query('only')) && isset($kinds[$request->query('only')]) ? $request->query('only') : null;
        $short = $q !== '' && mb_strlen($q) < self::MIN;

        $found = [];
        if ($q !== '' && ! $short) {
            $words = explode(' ', $q);
            foreach ($only ? [$only => $kinds[$only]] : $kinds as $kind => $_) {
                $page = $this->{$kind}($words, $q)->paginate($only ? 50 : self::FIRST, ['*'], 'page', $only ? null : 1)->withQueryString();
                if ($page->total()) {
                    $found[$kind] = $page;
                }
            }
        }

        return view('pages.search', [
            'q' => $q, 'short' => $short, 'only' => $only, 'kinds' => $kinds, 'found' => $found,
            'today' => isset($found['machines']) ? Availability::check(CarbonImmutable::today(), CarbonImmutable::today(), null)->keyBy(fn ($r) => $r->machine->id) : collect(),
        ]);
    }

    /** The kinds this person may search. @return array<string, array{0: string, 1: string}> */
    public static function kindsFor(Staff $staff): array
    {
        return array_filter(self::KINDS, fn ($k) => Access::allows($staff, $k[1]));
    }

    /** What the box says: only what this person can find. */
    public static function placeholder(Staff $staff): string
    {
        return Access::allows($staff, 'accounts') ? 'Search unit, client or invoice no.' : 'Search unit, client or job no.';
    }

    private function machines(array $words, string $q): Builder
    {
        $m = Machine::query();
        foreach ($words as $word) {
            $m->where(fn ($w) => self::unitLike($w, $word)->orWhere('model', 'like', self::like($word))->orWhere('category', 'like', self::like($word))
                ->orWhere('serial_no', 'like', self::like($word))->orWhere('pma_no', 'like', self::like($word)));
        }

        // The unit typed, then units starting with it, then the rest; inactive machines last.
        return $m->orderByRaw(self::UNIT.' = ? DESC', [self::squash($q)])->orderByRaw(self::UNIT.' LIKE ? DESC', [self::escape(self::squash($q)).'%'])
            ->orderBy('hidden')->orderBy('unit_id');
    }

    private function clients(array $words, string $q): Builder
    {
        $c = Client::live();
        foreach ($words as $word) {
            $like = self::like($word);
            $c->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('pic_name', 'like', $like)->orWhere('phone', 'like', $like)->orWhere('email', 'like', $like));
        }

        return $c->withCount('jobs')->orderByRaw('name LIKE ? DESC', [self::escape($q).'%'])->orderByDesc('jobs_count')->orderBy('name');
    }

    private function jobs(array $words, string $q): Builder
    {
        $j = RentalJob::live()->with(['machine.serviceDue', 'client', 'movements']);
        foreach ($words as $word) {
            $like = self::like($word);
            $j->where(fn ($w) => $w->where('site_name', 'like', $like)
                ->orWhere(fn ($p) => $p->where('mmhe', true)->where('mmhe_project', 'like', $like))
                ->orWhereIn('machine_id', self::unitLike(Machine::withTrashed(), $word)->select('id'))
                ->orWhereIn('client_id', Client::where('name', 'like', $like)->select('id'))
                // RJ-00123, rj123 or 123.
                ->when(preg_match('/^(?:rj-?)?0*(\d{1,9})$/i', $word, $no), fn ($w) => $w->orWhere('rental_jobs.id', (int) $no[1])));
        }
        if (preg_match('/^(?:rj[- ]?)?0*(\d{1,9})$/i', $q, $no)) {
            $j->orderByRaw('rental_jobs.id = ? DESC', [(int) $no[1]]);
        }
        $out = RentalJob::onRentNow()->pluck('id')->all() ?: [0];

        // On rent, then upcoming and tentative, then ended ones, newest first.
        return $j->orderByRaw('rental_jobs.id IN ('.implode(',', array_fill(0, count($out), '?')).') DESC', $out)
            ->orderByRaw("(rental_jobs.start_date > ? AND rental_jobs.status != 'cancelled') DESC", [today()->toDateString()])
            ->orderByDesc('rental_jobs.start_date')->orderByDesc('rental_jobs.id');
    }

    private function invoices(array $words, string $q): Builder
    {
        $i = InvoiceLine::query()->invoices();
        foreach ($words as $word) {
            $like = self::like($word);
            $i->where(fn ($w) => $w->where('invoice_no', 'like', $like)->orWhere('cn_no', 'like', $like)
                ->orWhere('client_name', 'like', $like)->orWhere(fn ($u) => self::unitLike($u, $word, 'machine_unit_id')));
        }

        return $i->orderByRaw('COALESCE(invoice_no, \'\') LIKE ? DESC', [self::like($q)])
            ->orderByRaw('CASE WHEN invoiced THEN COALESCE(invoice_date, due_date) ELSE due_date END DESC')->orderByDesc('id');
    }

    /** Not by remarks: they often list prices, see App\Support\Money. */
    private function backcharges(array $words, string $q): Builder
    {
        $b = BackCharge::whereNull('deleted_at')->with(['job.client', 'job.machine']);
        foreach ($words as $word) {
            $like = self::like($word);
            // Glide left client and machine blank on some rows: the job's count too.
            $b->where(fn ($w) => $w->where('invoice_no', 'like', $like)->orWhere('client_name', 'like', $like)
                ->orWhere(fn ($u) => self::unitLike($u, $word, 'machine_unit_id'))
                ->orWhereIn('job_id', DB::table('rental_jobs')->select('id')->where(fn ($s) => $s
                    ->whereIn('machine_id', self::unitLike(Machine::withTrashed(), $word)->select('id'))
                    ->orWhereIn('client_id', Client::where('name', 'like', $like)->select('id')))));
        }

        return $b->orderByRaw('COALESCE(invoice_no, \'\') LIKE ? DESC', [self::like($q)])->orderByDesc('created_at')->orderByDesc('id');
    }

    /** A unit no. without its dashes and spaces, so "eb145d" and "EB1 45D" find EB1-45D. */
    private const UNIT = "REPLACE(REPLACE(unit_id, '-', ''), ' ', '')";

    private static function unitLike(Builder $w, string $word, string $column = 'unit_id'): Builder
    {
        $w->where($column, 'like', self::like($word));
        $bare = self::squash($word);

        return $bare === '' ? $w : $w->orWhereRaw(str_replace('unit_id', $column, self::UNIT).' LIKE ?', ['%'.self::escape($bare).'%']);
    }

    private static function squash(string $text): string
    {
        return str_replace(['-', ' '], '', $text);
    }

    private static function like(string $text): string
    {
        return '%'.self::escape($text).'%';
    }

    private static function escape(string $text): string
    {
        return addcslashes($text, '\\%_');
    }
}
