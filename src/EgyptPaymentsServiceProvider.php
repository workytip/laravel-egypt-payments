<?php

namespace Workytip\EgyptPayments;

use Illuminate\Support\ServiceProvider;

/**
 * Registered automatically by Laravel's package discovery (composer.json → extra.laravel).
 *
 * register(): merges the package's default config under yours, and binds the manager as a
 * singleton (one per application, so each gateway object, and the fake's memory, is reused).
 * boot(): lets you copy the config file into your app with
 *   php artisan vendor:publish --tag=egypt-payments-config
 */
final class EgyptPaymentsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/egypt-payments.php', 'egypt-payments');

        $this->app->singleton(PaymentsManager::class, fn ($app) => new PaymentsManager($app));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/egypt-payments.php' => config_path('egypt-payments.php')], 'egypt-payments-config');
        }
    }
}
