<?php

namespace App\Providers;

use App\Models\User;
use App\Services\Settings;
use App\Support\BusinessContext;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(BusinessContext::class);
        $this->app->singleton(Settings::class);
    }

    public function boot(): void
    {
        // Makes @can('sales.refund') / Gate::allows('sales.refund') use the role matrix.
        Gate::before(function (User $user, string $ability) {
            return str_contains($ability, '.') ? $user->hasPermission($ability) : null;
        });
    }
}
