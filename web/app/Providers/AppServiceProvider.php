<?php

namespace App\Providers;

use App\Models\Staff;
use App\Support\Access;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        ResetPassword::toMailUsing(function (Staff $staff, string $token) {
            $url = route('password.reset', ['token' => $token, 'email' => $staff->email]);

            return (new MailMessage)
                ->subject('Set your Rental Track password')
                ->greeting('Hi '.$staff->name.',')
                ->line('Tap the button to set your Rental Track password. The link works for 60 minutes.')
                ->action('Set my password', $url)
                ->line('If you did not ask for this, you can ignore this email. Your password stays the same.');
        });

        Gate::define('admin', fn (Staff $staff) => $staff->isAdmin());
        // Module access, e.g. @can('module', ['accounts', 'edit'])
        Gate::define('module', fn (Staff $staff, string $module, string $level = 'view') => Access::allows($staff, $module, $level));
        Gate::define('mark-moves', fn (Staff $staff) => Access::canMarkMoves($staff));
    }
}
