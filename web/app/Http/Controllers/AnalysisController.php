<?php

namespace App\Http\Controllers;

use App\Support\Analysis;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Analysis (module "reports": sales, accounts and admin by default) and the Rental Rate list (update-51). */
class AnalysisController extends Controller
{
    private const SORT = ['unit', 'model', 'available', 'rented', 'util', 'firmed', 'potential', 'dollar'];

    public function index(Request $request)
    {
        $today = CarbonImmutable::today();
        $preset = (string) $request->query('range', '');
        [$from, $to] = match ($preset) {
            'this_month' => [$today->startOfMonth(), $today->endOfMonth()->startOfDay()],
            'last_month' => [$today->subMonthNoOverflow()->startOfMonth(), $today->subMonthNoOverflow()->endOfMonth()->startOfDay()],
            'last_3' => [$today->subMonthsNoOverflow(3)->startOfMonth(), $today->subMonthNoOverflow()->endOfMonth()->startOfDay()],
            'last_year' => [$today->subYear()->startOfYear(), $today->subYear()->endOfYear()->startOfDay()],
            'last_12' => [$today->subMonthsNoOverflow(12)->startOfMonth(), $today->subMonthNoOverflow()->endOfMonth()->startOfDay()],
            default => [self::date($request->query('from')) ?? $today->startOfYear(), self::date($request->query('to')) ?? $today->endOfMonth()->startOfDay()],
        };
        if ($to->lt($from)) {
            [$from, $to] = [$to, $from];
        }
        if ($from->diffInDays($to) > Analysis::MAX_DAYS) {
            $from = $to->subDays(Analysis::MAX_DAYS);
        }

        $a = Analysis::build($from, $to);

        // Header cards, as in Glide: today, last 3 months and last 6 months (up to today).
        $cards = [
            'Today' => Analysis::utilization($today, $today),
            'Last 3 months' => Analysis::utilization($today->subMonthsNoOverflow(3)->addDay(), $today),
            'Last 6 months' => Analysis::utilization($today->subMonthsNoOverflow(6)->addDay(), $today),
        ];

        $q = trim((string) $request->query('q', '')) ?: null;
        $rows = collect($a['rows'])->map(fn ($r) => $r + [
            'util' => $r['available'] ? $r['rented'] / $r['available'] : null,
            'dollar' => $r['potential'] ? $r['firmed'] / $r['potential'] : null,
        ])->when($q, fn ($c) => $c->filter(fn ($r) => stripos($r['unit'].' '.$r['model'], $q) !== false));
        $sort = in_array($request->query('sort'), self::SORT, true) ? $request->query('sort') : 'util';
        $key = fn ($r) => match ($sort) { 'unit' => strtolower($r['unit']), 'model' => strtolower((string) $r['model']), default => $r[$sort] ?? -1 };
        $rows = ($request->query('sort') ? $request->query('dir') === 'desc' : true) ? $rows->sortByDesc($key) : $rows->sortBy($key);

        return view('analysis.index', [
            'a' => $a, 'from' => $from, 'to' => $to, 'preset' => $preset, 'cards' => $cards, 'rows' => $rows->values(), 'q' => $q,
            'excluded' => Analysis::excluded(),
        ]);
    }

    private static function date($value): ?CarbonImmutable
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? CarbonImmutable::parse($value) : null;
    }

    /** Rental Rate: End User and Cross Rental Partners rates per model. */
    public function rates()
    {
        return view('analysis.rates', ['models' => self::rateModels(), 'units' => self::unitsByModel()]);
    }

    public function editRate(Request $request)
    {
        $model = $request->query('model');
        $model = is_string($model) && $model !== '' ? $model : null;
        $row = $model !== null ? collect(self::rateModels())->firstWhere('model', $model) : null;
        abort_if($model !== null && ! $row, 404);

        return view('analysis.rate-form', ['row' => $row, 'types' => FleetController::TYPES]);
    }

    public function saveRate(Request $request)
    {
        $data = $request->validate([
            'original' => ['nullable', 'string', 'max:255'],
            'model' => ['required', 'string', 'max:255'],
            'machine_type' => ['nullable', 'in:'.implode(',', array_keys(FleetController::TYPES))],
            'eu_monthly' => ['nullable', 'numeric', 'min:0', 'max:9999999'], 'eu_weekly' => ['nullable', 'numeric', 'min:0', 'max:9999999'], 'eu_daily' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'cr_monthly' => ['nullable', 'numeric', 'min:0', 'max:9999999'], 'cr_weekly' => ['nullable', 'numeric', 'min:0', 'max:9999999'], 'cr_daily' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
        ], ['model.required' => 'Enter the model.']);
        $model = trim($data['model']);
        $original = $data['original'] ?? null;
        if ($model !== $original && DB::table('rate_card')->where('model', $model)->exists()) {
            return back()->withInput()->with('error', 'Model '.$model.' already has rates. Edit that one instead.');
        }

        DB::transaction(function () use ($data, $model, $original) {
            if ($original !== null) {
                DB::table('rate_card')->where('model', $original)->delete();
            }
            foreach (['own_fleet' => 'eu', 'cross_rent' => 'cr'] as $ownership => $p) {
                DB::table('rate_card')->insert([
                    'model' => $model, 'machine_type' => $data['machine_type'] ?? null, 'ownership' => $ownership,
                    'monthly_rate' => $data[$p.'_monthly'] ?? null, 'weekly_rate' => $data[$p.'_weekly'] ?? null, 'daily_rate' => $data[$p.'_daily'] ?? null,
                ]);
            }
        });

        return redirect()->route('rates')->with('status', 'Rates for '.$model.' saved.');
    }

    public function deleteRate(Request $request)
    {
        $model = (string) $request->input('model');
        DB::table('rate_card')->where('model', $model)->delete();

        return redirect()->route('rates')->with('status', 'Rates for '.$model.' removed.');
    }

    /** One entry per model: End User (own_fleet row) and Cross Rental Partners (cross_rent row). */
    public static function rateModels(): array
    {
        $out = [];
        foreach (DB::table('rate_card')->orderBy('id')->get() as $r) {
            $out[$r->model] ??= ['model' => $r->model, 'machine_type' => $r->machine_type, 'eu' => null, 'cr' => null];
            $out[$r->model][$r->ownership === 'cross_rent' ? 'cr' : 'eu'] = $r;
            if ($r->ownership === 'own_fleet' && $r->machine_type) {
                $out[$r->model]['machine_type'] = $r->machine_type;
            }
        }

        return array_values($out);
    }

    /** Counted own fleet units per rate-card model key. */
    private static function unitsByModel(): array
    {
        return Analysis::counted()->countBy(fn ($m) => Analysis::modelKey($m->model))->all();
    }
}
