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
        foreach (['auth-register' => 5, 'auth-login' => 10, 'auth-captcha' => 15, 'auth-region' => 30] as $name => $limit) {
            RateLimiter::for($name, fn (Request $request) => Limit::perMinute($limit)->by($request->ip()));
        }
        RateLimiter::for('guest-support', fn (Request $request) => [
            Limit::perMinute(5)->by('guest-support:ip:'.$request->ip()),
            Limit::perMinute(30)->by('guest-support:global'),
        ]);
    }
}
