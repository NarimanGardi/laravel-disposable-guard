<?php

namespace NarimanGardi\DisposableGuard\Tests\Stores;

use Illuminate\Support\Facades\DB;
use NarimanGardi\DisposableGuard\Stores\DatabaseStore;
use NarimanGardi\DisposableGuard\Tests\TestCase;

class DatabaseStoreTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createDomainsTable();
    }

    protected function store(): DatabaseStore
    {
        return new DatabaseStore($this->app['db'], null, 'disposable_domains');
    }

    public function test_a_fresh_table_is_empty(): void
    {
        $store = $this->store();

        $this->assertTrue($store->isEmpty());
        $this->assertSame(0, $store->count());
        $this->assertFalse($store->containsAny(['mailinator.com']));
        $this->assertFalse($store->containsAny([]));
    }

    public function test_replace_stores_domains_once(): void
    {
        $store = $this->store();

        $this->assertSame(2, $store->replace(['mailinator.com', 'yopmail.com', 'mailinator.com', '']));
        $this->assertSame(2, $store->count());
        $this->assertFalse($store->isEmpty());
        $this->assertTrue($store->containsAny(['mailinator.com']));
        $this->assertTrue($store->containsAny(['x.yopmail.com', 'yopmail.com']));
        $this->assertFalse($store->containsAny(['gmail.com']));
    }

    public function test_replace_adds_new_and_removes_dropped_domains(): void
    {
        $store = $this->store();
        $store->replace(['keep.com', 'drop.com']);
        $store->replace(['keep.com', 'new.com']);

        $this->assertSame(['keep.com', 'new.com'], DB::table('disposable_domains')->orderBy('domain')->pluck('domain')->all());
    }

    public function test_replace_only_writes_the_difference(): void
    {
        $store = $this->store();
        $store->replace(['a.com', 'b.com']);

        DB::enableQueryLog();
        $store->replace(['a.com', 'b.com']);
        $writes = array_filter(DB::getQueryLog(), fn ($query) => ! str_starts_with(strtolower($query['query']), 'select'));

        $this->assertSame([], $writes);
    }

    public function test_replace_handles_more_rows_than_one_chunk(): void
    {
        $store = $this->store();

        $domains = array_map(fn (int $i) => "domain{$i}.com", range(1, 1750));
        $this->assertSame(1750, $store->replace($domains));
        $this->assertSame(1750, $store->count());

        $store->replace(array_slice($domains, 0, 100));
        $this->assertSame(100, $store->count());
        $this->assertTrue($store->containsAny(['domain100.com']));
        $this->assertFalse($store->containsAny(['domain101.com']));
    }

    public function test_it_uses_the_configured_connection_and_table(): void
    {
        config([
            'database.connections.second' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'disposable-guard.stores.database.connection' => 'second',
            'disposable-guard.stores.database.table' => 'blocked_domains',
        ]);

        $this->createDomainsTable();

        $store = new DatabaseStore($this->app['db'], 'second', 'blocked_domains');
        $store->replace(['mailinator.com']);

        $this->assertSame(1, DB::connection('second')->table('blocked_domains')->count());
        $this->assertSame(0, DB::table('disposable_domains')->count());
    }
}
