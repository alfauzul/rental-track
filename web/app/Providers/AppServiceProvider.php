<?php

namespace App\Providers;

use App\Models\Staff;
use App\Support\Access;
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
        Gate::define('admin', fn (Staff $staff) => $staff->isAdmin());
        // Module access, e.g. @can('module', ['accounts', 'edit'])
        Gate::define('module', fn (Staff $staff, string $module, string $level = 'view') => Access::allows($staff, $module, $level));
    }
}
