<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use App\Models\UserServicePackage;
use App\Observers\UserServicePackageObserver;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        UserServicePackage::observe(UserServicePackageObserver::class);
    }
}
