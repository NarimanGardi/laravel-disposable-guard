<?php

namespace NarimanGardi\DisposableGuard\Tests;

use NarimanGardi\DisposableGuard\DisposableGuardServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected string $temporaryDirectory;

    /** @var array<int, array<string, mixed>> */
    protected array $migrated = [];

    protected bool $customMigrated = false;

    protected function setUp(): void
    {
        $this->temporaryDirectory = sys_get_temp_dir().'/disposable-guard-'.bin2hex(random_bytes(6));

        parent::setUp();
    }

    protected function tearDown(): void
    {
        // A real database server keeps tables between tests.
        foreach ($this->migrated as $configuration) {
            config($configuration);
            $this->domainsTableMigration()->down();
        }

        if ($this->customMigrated) {
            $this->customDomainsTableMigration()->down();
        }

        parent::tearDown();

        $this->deleteDirectory($this->temporaryDirectory);
    }

    protected function getPackageProviders($app): array
    {
        return [DisposableGuardServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('disposable-guard.stores.file.path', $this->temporaryDirectory.'/domains.txt');

        // In-memory SQLite unless CI points the suite at a real server with
        // DB_CONNECTION=mysql|pgsql (plus the usual DB_* variables).
        $driver = env('DB_CONNECTION', 'sqlite');

        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', $driver === 'sqlite'
            ? ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']
            : [
                'driver' => $driver,
                'host' => env('DB_HOST', '127.0.0.1'),
                'port' => env('DB_PORT', $driver === 'pgsql' ? '5432' : '3306'),
                'database' => env('DB_DATABASE', 'disposable_guard_test'),
                'username' => env('DB_USERNAME', 'root'),
                'password' => env('DB_PASSWORD', ''),
                'charset' => $driver === 'pgsql' ? 'utf8' : 'utf8mb4',
                'collation' => $driver === 'pgsql' ? null : 'utf8mb4_unicode_ci',
                'prefix' => '',
            ]);
        $app['config']->set('cache.default', 'array');
    }

    protected function deleteDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        foreach (array_diff(scandir($directory) ?: [], ['.', '..']) as $entry) {
            $path = $directory.'/'.$entry;

            is_dir($path) ? $this->deleteDirectory($path) : unlink($path);
        }

        rmdir($directory);
    }

    protected function createDomainsTable(): void
    {
        $this->migrated[] = [
            'disposable-guard.stores.database.connection' => config('disposable-guard.stores.database.connection'),
            'disposable-guard.stores.database.table' => config('disposable-guard.stores.database.table'),
        ];

        $this->domainsTableMigration()->down();
        $this->domainsTableMigration()->up();
    }

    protected function createCustomDomainsTable(): void
    {
        $this->customMigrated = true;

        $this->customDomainsTableMigration()->down();
        $this->customDomainsTableMigration()->up();
    }

    protected function customDomainsTableMigration(): object
    {
        return require __DIR__.'/../database/migrations/create_disposable_custom_domains_table.php';
    }

    protected function domainsTableMigration(): object
    {
        return require __DIR__.'/../database/migrations/create_disposable_domains_table.php';
    }
}
