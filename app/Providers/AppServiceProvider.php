<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        //
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        // Limiter untuk semua route scan CP3.
        // Dihitung per device kalau FE mengirim header X-Device-Id,
        // kalau tidak ada dihitung per IP.
        RateLimiter::for('fast-scan', function (Request $request) {
            $key = $request->header('X-Device-Id') ?: $request->ip();

            return Limit::perMinute(1200)->by($key);
        });
    }
}