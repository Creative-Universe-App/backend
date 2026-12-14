<?php

namespace App\Providers;

use App\Http\Controllers\Auth\PortalSessionController;
use App\Services\Doran\DevelopmentDoranLogin;
use App\Services\Doran\DoranLoginPort;
use App\Services\Doran\SyntheticDoranLogin;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(DoranLoginPort::class, SyntheticDoranLogin::class);
        $this->app->when(PortalSessionController::class)
            ->needs(DoranLoginPort::class)
            ->give(DevelopmentDoranLogin::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
