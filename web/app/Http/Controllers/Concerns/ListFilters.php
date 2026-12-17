<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\Request;

/** The filter bar of the accounts lists: date range, search, client, and rows per page. */
trait ListFilters
{
    public const PER_PAGE = [30, 50, 100];

    /** @return array{from: ?string, to: ?string, q: string, client: string, per: int} */
    protected function filterValues(Request $request): array
    {
        $date = fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;
        $per = (int) $request->query('per');

        return [
            'from' => $date($request->query('from')),
            'to' => $date($request->query('to')),
            'q' => trim((string) $request->query('q')),
            'client' => trim((string) $request->query('client')),
            'per' => in_array($per, self::PER_PAGE, true) ? $per : 30,
        ];
    }

    /** Applies the date range to $dateSql, search to $searchCols, and the client to $clientCol. */
    protected function applyFilters($query, array $f, string $dateSql, array $searchCols, string $clientCol = 'client_name')
    {
        return $query
            ->when($f['from'], fn ($w) => $w->whereRaw("$dateSql >= ?", [$f['from']]))
            ->when($f['to'], fn ($w) => $w->whereRaw("$dateSql <= ?", [$f['to']]))
            ->when($f['client'] !== '', fn ($w) => $w->where($clientCol, $f['client']))
            ->when($f['q'] !== '', fn ($w) => $w->where(function ($w) use ($f, $searchCols) {
                foreach ($searchCols as $col) {
                    $w->orWhere($col, 'like', '%'.$f['q'].'%');
                }
            }));
    }
}
