<?php

namespace App\Http\Controllers;

use App\Models\Staff;
use App\Support\Access;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AccessController extends Controller
{
    public function profile(Request $request)
    {
        $me = $request->user();

        return view('pages.profile', [
            'person' => $me,
            'levels' => Access::levelsFor($me),
            'defaults' => Access::roleDefaults(),
            'canEdit' => $me->isAdmin(),
            'activeCount' => Staff::where('active', true)->count(),
        ]);
    }

    public function team()
    {
        return view('team.index', ['people' => Staff::orderByDesc('active')->orderBy('name')->get()]);
    }

    public function member(Staff $staff)
    {
        return view('team.show', [
            'person' => $staff,
            'levels' => Access::levelsFor($staff),
            'defaults' => Access::roleDefaults(),
        ]);
    }

    public function save(Request $request, Staff $staff)
    {
        $rules = ['role' => ['required', Rule::in(array_keys(Access::ROLES))]];
        foreach (Access::MODULES as $key => $_) {
            $rules["m.$key"] = ['nullable', Rule::in(array_keys(Access::LEVELS))];
        }
        $data = $request->validate($rules);
        if ($staff->is($request->user()) && $data['role'] !== 'admin') {
            return back()->with('error', 'You cannot remove your own admin role. Ask another admin.');
        }
        Access::save($staff, $data['role'], $data['m'] ?? []);

        return back()->with('saved', true);
    }
}
