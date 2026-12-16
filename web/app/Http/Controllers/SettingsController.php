<?php

namespace App\Http\Controllers;

use App\Billing\DailySummary;
use App\Billing\MonthlySummary;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Validation\Validator;

/** Account settings (admins only): the invoice emails, on/off and who gets them. */
class SettingsController extends Controller
{
    public function edit()
    {
        return view('settings.accounts', [
            'dailyOn' => DailySummary::enabled(),
            'dailyTo' => implode('; ', DailySummary::recipients()),
            'monthlyOn' => MonthlySummary::enabled(),
            'monthlyTo' => implode('; ', MonthlySummary::recipients()),
        ]);
    }

    public function update(Request $request)
    {
        $request->validate(['daily_to' => ['nullable', 'string', 'max:2000'], 'monthly_to' => ['nullable', 'string', 'max:2000']]);
        $daily = Settings::emails($request->input('daily_to'));
        $monthly = Settings::emails($request->input('monthly_to'));

        validator($request->all())->after(function (Validator $v) use ($request, $daily, $monthly) {
            foreach (['daily' => $daily, 'monthly' => $monthly] as $key => $list) {
                foreach ($list as $email) {
                    if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                        $v->errors()->add($key.'_to', '"'.$email.'" is not a valid email address.');
                    }
                }
                if ($request->boolean($key.'_on') && ! $list) {
                    $v->errors()->add($key.'_to', 'Enter at least one email address, or untick the box.');
                }
                if (count($list) > 30) {
                    $v->errors()->add($key.'_to', 'At most 30 addresses.');
                }
            }
        })->validate();

        $by = $request->user()->name;
        Settings::set('invoice_daily_enabled', $request->boolean('daily_on') ? '1' : '0', $by);
        Settings::set('invoice_daily_to', implode('; ', $daily), $by);
        Settings::set('invoice_monthly_enabled', $request->boolean('monthly_on') ? '1' : '0', $by);
        Settings::set('invoice_monthly_to', implode('; ', $monthly), $by);

        return redirect()->route('settings.accounts')->with('status', 'Settings saved.');
    }

    /** Sends one now to the saved list, so the admin can check it arrives (even if switched off). */
    public function test(string $which)
    {
        try {
            $n = $which === 'daily' ? DailySummary::send(true, true) : MonthlySummary::send(null, true);
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', 'The email could not be sent right now. Please try again later.');
        }

        return back()->with($n ? 'status' : 'error', $n
            ? 'Test email sent to '.$n.' '.str('address')->plural($n).'.'
            : 'Nothing sent. Save at least one email address first.');
    }
}
