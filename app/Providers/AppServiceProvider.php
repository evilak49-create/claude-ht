<?php

namespace App\Providers;

use App\Policies\AdminResourcePolicy;
use App\Support\AdminAccess;
use App\Support\RetryingDatabaseCacheStore;
use Illuminate\Cache\CacheManager;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->callAfterResolving('cache', function (CacheManager $cache): void {
            $cache->extend('retrying-database', function ($app, array $config) use ($cache) {
                $connection = $config['connection'] ?? null;
                $store = new RetryingDatabaseCacheStore(
                    $app['db']->connection($connection),
                    $config['table'],
                    $config['prefix'] ?? $app['config']->get('cache.prefix'),
                    $config['lock_table'] ?? 'cache_locks',
                    $config['lock_lottery'] ?? [2, 100],
                    $config['lock_timeout'] ?? 86400,
                    $config['serializable_classes'] ?? $app['config']->get('cache.serializable_classes'),
                );

                return $cache->repository(
                    $store->setLockConnection($app['db']->connection($config['lock_connection'] ?? $connection)),
                    $config,
                );
            });
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        foreach (array_keys(AdminAccess::MODELS) as $model) {
            Gate::policy($model, AdminResourcePolicy::class);
        }

        foreach (['auth-register' => 5, 'auth-login' => 10, 'auth-captcha' => 15, 'auth-region' => 30] as $name => $limit) {
            RateLimiter::for($name, fn (Request $request) => Limit::perMinute($limit)->by($request->ip()));
        }
        RateLimiter::for('guest-support', fn (Request $request) => [
            Limit::perMinute(5)->by('guest-support:ip:'.$request->ip()),
            Limit::perMinute(30)->by('guest-support:global'),
        ]);
    }
}
