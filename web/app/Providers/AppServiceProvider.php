<?php

namespace App\Providers;

use App\Models\Staff;
use App\Support\Access;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Blade;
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
        Gate::define('reopen-reports', fn (Staff $staff) => Access::canReopenReports($staff));
        Gate::define('upload-clock', fn (Staff $staff) => Access::canUploadClock($staff));

        // Buttons and links show only to people who can open the page behind them (update-126):
        // @opens('fleet.show') ... @endopens around a button; <a @href('fleet.show', $m)> for a name that stays as plain text; <tr @rowhref(...)> for a row.
        Blade::if('opens', fn (string $route) => Access::opens(auth()->user(), $route));
        Blade::directive('href', fn (string $args) => "<?php echo \\App\\Support\\Access::link('href', $args); ?>");
        Blade::directive('rowhref', fn (string $args) => "<?php echo \\App\\Support\\Access::link('data-href', $args); ?>");
    }
}
