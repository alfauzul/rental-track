<?php

namespace App\Http\Controllers;

use App\Hr\Hr;
use App\Hr\HrFiles;
use App\Models\Staff;
use App\Support\Team;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/** Own profile: phone, email and photo (update-85). Access levels are not shown: admins set them in the staff form. */
class ProfileController extends Controller
{
    /** Minutes the confirm link for a new email works. */
    private const LINK_MINUTES = 60;

    public function show(Request $request)
    {
        return view('pages.profile', ['person' => $request->user()]);
    }

    /**
     * Saves the phone number. A new email is only used once the link sent to it has been confirmed, because people sign
     * in and reset their password with it: a typing mistake must not lock anyone out.
     */
    public function update(Request $request)
    {
        $me = $request->user();
        $data = Team::account(['name' => $me->name] + $request->only('email', 'phone'), $me);
        $newEmail = $data['email'] !== Str::lower((string) $me->email);
        if ($newEmail) {
            $request->validate(['current_password' => ['required', 'current_password']], [
                'current_password.required' => 'Enter your current password to change your email.',
                'current_password.current_password' => 'Your current password is not right.',
            ]);
        }
        $me->forceFill(['phone' => $data['phone'] ?? null])->save();
        if (! $newEmail) {
            return back()->with('status', 'Your details are saved.');
        }

        $token = Crypt::encryptString(json_encode(['id' => $me->id, 'from' => $me->email, 'to' => $data['email'],
            'key' => sha1((string) $me->password), 'until' => now()->addMinutes(self::LINK_MINUTES)->timestamp]));
        try {
            Mail::raw("Hi {$me->name},\n\nOpen this link and tap Confirm to use this address for Rental Track:\n".route('email.confirm', ['t' => $token])
                ."\n\nThe link works for ".self::LINK_MINUTES." minutes. Until you confirm, you sign in with your old email.\nIf you did not ask for this, ignore this email.\n",
                fn ($m) => $m->to($data['email'])->subject('Confirm your new Rental Track email'));
        } catch (\Throwable $e) {
            report($e);

            return back()->withInput()->with('error', 'The confirmation email could not be sent right now, so your email is unchanged. Please try again later.');
        }

        return back()->with('status', 'We sent a link to '.$data['email'].'. Open it and tap Confirm to finish. Until then, keep signing in with '.$me->email.'.');
    }

    /** The page the link opens. It changes nothing by itself, as mail programs open links to check them. */
    public function confirm(Request $request)
    {
        [$staff, $to] = $this->link($request);

        return view('auth.confirm-email', ['staff' => $staff, 'to' => $to, 'token' => $request->query('t')]);
    }

    public function confirmSave(Request $request)
    {
        [$staff, $to] = $this->link($request);
        if (! $staff) {
            return redirect()->route('email.confirm');
        }
        $old = $staff->email;
        Team::update($staff, Team::account(['name' => $staff->name, 'email' => $to, 'phone' => $staff->phone], $staff));
        Hr::audit($staff->id, 'email_changed', 'staff', $staff->id, "{$staff->name}: $old to $to");
        try {
            Mail::raw("Hi {$staff->name},\n\nYour Rental Track email was changed to $to. Sign in with that address from now on.\nIf this was not you, tell your admin straight away.\n",
                fn ($m) => $m->to($old)->subject('Your Rental Track email was changed'));
        } catch (\Throwable $e) {
            report($e);
        }

        return redirect()->route($request->user() ? 'profile' : 'login')->with('status', "Your email is now $to. Use it to sign in.");
    }

    public function photo(Request $request)
    {
        return HrFiles::response(DB::table('hr_profiles')->where('staff_id', $request->user()->id)->value('photo'));
    }

    /** The same photo as in HR. An empty one removes it. */
    public function savePhoto(Request $request)
    {
        $photo = $request->input('photo');
        HrFiles::setProfilePhoto($request->user()->id, is_string($photo) && $photo !== '' ? $photo : null);

        return response()->json(['ok' => true]);
    }

    /** @return array{?Staff, ?string} the person and their new email, or nulls when the link no longer works */
    private function link(Request $request): array
    {
        try {
            $d = json_decode(Crypt::decryptString((string) $request->input('t')), true);
        } catch (\Throwable) {
            return [null, null];
        }
        $staff = is_array($d) && isset($d['until']) && $d['until'] >= now()->timestamp ? Staff::where('active', true)->find($d['id']) : null;
        // Used once, and no longer valid after a password or email change.
        if (! $staff || $staff->email !== $d['from'] || ! hash_equals(sha1((string) $staff->password), $d['key'])) {
            return [null, null];
        }

        return [$staff, $d['to']];
    }
}
