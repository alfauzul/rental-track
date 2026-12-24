<?php

namespace App\Http\Controllers;

use App\Hr\Hr;
use App\Hr\HrFiles;
use App\Models\Staff;
use App\Support\Access;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The HR section's pages (update-64), and the photos and attachments they show.
 * The pages are drawn by public/js/hr.js, which talks to HrApiController.
 */
class HrController extends Controller
{
    /** page key (as in hr.js) => title */
    private const PAGES = ['today' => 'HR', 'lv' => 'Leave', 'to' => 'Time Off', 'ts' => 'Timesheet', 'att' => 'Attendance',
        'ap' => 'Approvals', 'adm' => 'HR Admin'];

    public function page(Request $request, string $page)
    {
        $me = $request->user();
        abort_unless(Hr::isMember($me), 403);
        abort_if($page === 'ap' && ! Hr::isBoss($me), 403);
        abort_if($page === 'adm' && ! Hr::seesAdmin($me), 403);

        return view('hr.page', ['page' => $page, 'title' => self::PAGES[$page], 'person' => Hr::person($me),
            // For the staff form: only admins add accounts and set access levels.
            'access' => $page === 'adm' && $me->isAdmin() ? ['roles' => Access::ROLES, 'levels' => Access::LEVELS, 'defaults' => Access::roleDefaults(),
                'modules' => array_map(fn ($m) => $m['name'], Access::roleModules())] : null]);
    }

    /** Profile photo: any HR member may see it (the calendar and lists show them). */
    public function photo(Request $request, Staff $staff)
    {
        abort_unless(Hr::isMember($request->user()), 403);

        return HrFiles::response(DB::table('hr_profiles')->where('staff_id', $staff->id)->value('photo'));
    }

    public function selfie(Request $request, int $id, string $side)
    {
        $row = DB::table('hr_attendance')->find($id);
        abort_unless($row, 404);
        $this->mustSee($request, $row->user_id);

        return HrFiles::response($side === 'in' ? $row->in_photo : $row->out_photo);
    }

    public function attachment(Request $request, int $id)
    {
        $row = DB::table('hr_leaves')->find($id);
        abort_unless($row, 404);
        $this->mustSee($request, $row->user_id);

        return HrFiles::response($row->attachment);
    }

    /** Own records, or those of someone who reports to this person (HR admins: everyone). */
    private function mustSee(Request $request, int $owner): void
    {
        $me = Hr::person($request->user());
        abort_unless($me, 403);
        abort_unless($owner === (int) $me['id']
            || ($me['role'] !== 'staff' && Hr::row('SELECT 1 FROM hr_people u WHERE u.id=? AND '.Hr::scope($me), [$owner])), 403);
    }
}
