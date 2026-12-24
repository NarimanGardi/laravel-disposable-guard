<?php

namespace NarimanGardi\DisposableGuard\Tests;

use Illuminate\Support\ServiceProvider;
use NarimanGardi\DisposableGuard\DisposableGuardServiceProvider;

class ServiceProviderTest extends TestCase
{
    public function test_default_config_is_merged(): void
    {
        $this->assertSame('file', config('disposable-guard.store'));
        $this->assertSame(
            'https://disposable.github.io/disposable-email-domains/domains.txt',
            config('disposable-guard.source')
        );
        $this->assertTrue(config('disposable-guard.include_subdomains'));
        $this->assertFalse(config('disposable-guard.mx.enabled'));
    }

    public function test_application_config_overrides_defaults(): void
    {
        config(['disposable-guard.store' => 'database']);

        $this->assertSame('database', config('disposable-guard.store'));
        $this->assertSame('disposable_domains', config('disposable-guard.stores.database.table'));
    }

    public function test_config_file_is_publishable(): void
    {
        $paths = ServiceProvider::pathsToPublish(
            DisposableGuardServiceProvider::class,
            'disposable-guard-config'
        );

        $this->assertCount(1, $paths);
        $this->assertSame(config_path('disposable-guard.php'), array_values($paths)[0]);
        $this->assertFileExists(array_keys($paths)[0]);
    }
}
