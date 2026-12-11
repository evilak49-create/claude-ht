<?php

namespace App\Providers;

use App\Auth\AdministratorUserProvider;
use App\Policies\AdminResourcePolicy;
use App\Support\AdminAccess;
use App\Support\RetryingDatabaseCacheStore;
use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Cache\CacheManager;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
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
        FilamentTimezone::set(config('app.business_timezone'));

        Auth::provider('administrators', fn ($app, array $config) => new AdministratorUserProvider($app['hash'], $config['model']));

        foreach (array_keys(AdminAccess::MODELS) as $model) {
            Gate::policy($model, AdminResourcePolicy::class);
        }
    }
}
