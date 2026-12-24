<?php

namespace NarimanGardi\DisposableGuard;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Factory as ValidationFactory;
use InvalidArgumentException;
use NarimanGardi\DisposableGuard\Console\UpdateCommand;
use NarimanGardi\DisposableGuard\Contracts\DomainStore;
use NarimanGardi\DisposableGuard\Rules\NotDisposable;
use NarimanGardi\DisposableGuard\Stores\DatabaseStore;
use NarimanGardi\DisposableGuard\Stores\FileStore;

class DisposableGuardServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/disposable-guard.php', 'disposable-guard');

        $this->app->singleton(DomainStore::class, function ($app) {
            $config = $app['config']['disposable-guard'];

            return match ($config['store']) {
                'file' => new FileStore($config['stores']['file']['path']),
                'database' => new DatabaseStore(
                    $app['db'],
                    $config['stores']['database']['connection'] ?? null,
                    $config['stores']['database']['table'],
                    $app['cache']->store($config['cache']['store'] ?? null),
                    $config['cache']['prefix'] ?? 'disposable-guard:',
                ),
                default => throw new InvalidArgumentException(
                    "Unsupported disposable-guard store [{$config['store']}]. Use \"file\" or \"database\"."
                ),
            };
        });

        $this->app->singleton(DisposableGuard::class, function ($app) {
            return new DisposableGuard(
                $app->make(DomainStore::class),
                $app['cache'],
                $app['config'],
                $app->make(MxLookup::class),
                $app->make(CustomDomains::class),
            );
        });

        $this->app->singleton(CustomDomains::class, function ($app) {
            return new CustomDomains($app['cache'], $app['config']);
        });

        $this->app->singleton(MxLookup::class, function ($app) {
            $config = $app['config']['disposable-guard'];

            return new MxLookup(
                $app['cache']->store($config['cache']['store'] ?? null),
                (int) ($config['mx']['cache_ttl'] ?? 86400),
                $config['cache']['prefix'] ?? 'disposable-guard:',
            );
        });

        $this->app->bind(DomainListUpdater::class, function ($app) {
            return new DomainListUpdater($app->make(DomainStore::class), $app['config']);
        });
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'disposable-guard');

        $this->callAfterResolving('validator', function (ValidationFactory $validator) {
            $this->registerRule($validator);
        });

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $this->scheduleUpdate($schedule);
        });

        if ($this->app->runningInConsole()) {
            $this->commands([UpdateCommand::class]);

            $this->publishes([
                __DIR__.'/../config/disposable-guard.php' => config_path('disposable-guard.php'),
            ], 'disposable-guard-config');

            $this->publishes([
                __DIR__.'/../database/migrations/create_disposable_domains_table.php' => database_path('migrations/2026_01_01_000000_create_disposable_domains_table.php'),
            ], 'disposable-guard-migrations');

            $this->publishes([
                __DIR__.'/../database/migrations/create_disposable_custom_domains_table.php' => database_path('migrations/2026_01_01_000001_create_disposable_custom_domains_table.php'),
            ], 'disposable-guard-custom-migrations');

            $this->publishes([
                __DIR__.'/../lang' => $this->app->langPath('vendor/disposable-guard'),
            ], 'disposable-guard-lang');
        }
    }

    /**
     * Register the "not_disposable" string rule. "not_disposable:mx" also
     * inspects the domain's mail servers.
     */
    protected function registerRule(ValidationFactory $validator): void
    {
        $validator->extend('not_disposable', function ($attribute, $value, $parameters, $validator) {
            // Set the message when the rule runs rather than when it is
            // registered, so it follows the locale of the current request.
            $validator->fallbackMessages['not_disposable'] = NotDisposable::message();

            $checkMx = in_array('mx', array_map('strtolower', $parameters), true) ? true : null;

            return NotDisposable::passesFor($value, $checkMx);
        });
    }

    protected function scheduleUpdate(Schedule $schedule): void
    {
        $config = $this->app['config']['disposable-guard'];

        if (! ($config['schedule']['enabled'] ?? true)) {
            return;
        }

        $event = $schedule->command('disposable-guard:update')
            ->dailyAt($config['schedule']['time'] ?? '03:17');

        // A shared table needs one update. A local file needs one per server,
        // so the file store must run everywhere and takes no lock.
        if ($config['store'] === 'database') {
            $event->onOneServer();
        }
    }
}
