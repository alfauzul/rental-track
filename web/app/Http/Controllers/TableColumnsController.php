<?php

namespace App\Http\Controllers;

use App\Support\Access;
use App\Support\TableColumns;
use Illuminate\Http\Request;

/** Saves the columns a person picked with the Columns button above a table (update-150). */
class TableColumnsController extends Controller
{
    public function save(Request $request, string $table)
    {
        $page = TableColumns::TABLES[$table]['page'] ?? abort(404);
        abort_unless(Access::opens($request->user(), $page), 403);
        $show = array_filter((array) $request->input('show', []), 'is_string');
        TableColumns::save($request->user(), $table, $request->boolean('standard') ? null : $show);

        // Back to the list with the same tab, filters and sorting.
        return redirect()->back(fallback: route($page));
    }
}
