<?php

namespace NarimanGardi\DisposableGuard\Tests;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use NarimanGardi\DisposableGuard\Contracts\DomainStore;
use NarimanGardi\DisposableGuard\Facades\DisposableGuard;

class UpdateCommandTest extends TestCase
{
    protected const SOURCE = 'https://lists.test/domains.txt';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('disposable-guard.source', self::SOURCE);
        $app['config']->set('disposable-guard.min_domains', 3);
    }

    protected function store(): DomainStore
    {
        return $this->app->make(DomainStore::class);
    }

    protected function listOf(int $count, string $prefix = 'temp'): string
    {
        return implode("\n", array_map(fn (int $i) => "{$prefix}{$i}.com", range(1, $count)))."\n";
    }

    public function test_it_downloads_and_stores_the_list(): void
    {
        Http::fake([self::SOURCE => Http::response("mailinator.com\nyopmail.com\ntemp.io\n", 200, ['ETag' => '"v1"'])]);

        $this->artisan('disposable-guard:update')
            ->expectsOutputToContain('updated: 3 domains (was 0)')
            ->assertSuccessful();

        $this->assertSame(3, $this->store()->count());
        $this->assertSame('"v1"', $this->store()->version());
        $this->assertTrue(DisposableGuard::isDisposable('a@mailinator.com'));

        Http::assertSent(fn (Request $request) => $request->url() === self::SOURCE
            && ! $request->hasHeader('If-None-Match')
            && $request->hasHeader('User-Agent', 'laravel-disposable-guard'));
    }

    public function test_an_unchanged_source_is_not_downloaded_again(): void
    {
        $this->store()->replace(['a.com', 'b.com', 'c.com'], '"v1"');

        Http::fake([self::SOURCE => Http::response('', 304)]);

        $this->artisan('disposable-guard:update')
            ->expectsOutputToContain('Already up to date (3 domains)')
            ->assertSuccessful();

        Http::assertSent(fn (Request $request) => $request->hasHeader('If-None-Match', '"v1"'));
        $this->assertTrue($this->store()->containsAny(['a.com']));
    }

    public function test_a_changed_source_replaces_the_list_and_the_version(): void
    {
        $this->store()->replace(['a.com', 'b.com', 'c.com'], '"v1"');

        Http::fake([self::SOURCE => Http::response("b.com\nc.com\nd.com\n", 200, ['ETag' => '"v2"'])]);

        $this->artisan('disposable-guard:update')
            ->expectsOutputToContain('updated: 3 domains (was 3)')
            ->assertSuccessful();

        $this->assertFalse($this->store()->containsAny(['a.com']));
        $this->assertTrue($this->store()->containsAny(['d.com']));
        $this->assertSame('"v2"', $this->store()->version());
    }

    public function test_force_ignores_the_saved_version(): void
    {
        $this->store()->replace(['a.com', 'b.com', 'c.com'], '"v1"');

        Http::fake([self::SOURCE => Http::response($this->listOf(3), 200, ['ETag' => '"v1"'])]);

        $this->artisan('disposable-guard:update --force')->assertSuccessful();

        Http::assertSent(fn (Request $request) => ! $request->hasHeader('If-None-Match'));
        $this->assertTrue($this->store()->containsAny(['temp1.com']));
    }

    public function test_the_saved_version_is_not_sent_when_the_list_is_gone(): void
    {
        $this->store()->replace(['a.com', 'b.com', 'c.com'], '"v1"');
        unlink(config('disposable-guard.stores.file.path'));

        Http::fake([self::SOURCE => Http::response($this->listOf(3), 200, ['ETag' => '"v1"'])]);

        $this->artisan('disposable-guard:update')->assertSuccessful();

        Http::assertSent(fn (Request $request) => ! $request->hasHeader('If-None-Match'));
        $this->assertSame(3, $this->store()->count());
    }

    public function test_a_list_that_is_too_small_is_rejected_and_the_old_one_kept(): void
    {
        Log::spy();
        $this->store()->replace(['a.com', 'b.com', 'c.com'], '"v1"');

        Http::fake([self::SOURCE => Http::response("only.com\n", 200, ['ETag' => '"v2"'])]);

        $this->artisan('disposable-guard:update --force')
            ->expectsOutputToContain('fewer than the required 3')
            ->assertFailed();

        $this->assertTrue($this->store()->containsAny(['a.com']));
        $this->assertFalse($this->store()->containsAny(['only.com']));
        $this->assertSame('"v1"', $this->store()->version());
        Log::shouldHaveReceived('error')->once();
    }

    public function test_an_error_page_served_with_status_200_is_rejected(): void
    {
        $this->store()->replace(['a.com', 'b.com', 'c.com']);

        Http::fake([self::SOURCE => Http::response("<!DOCTYPE html>\n<html>\n<body>\n<h1>Oops</h1>\n</body>\n</html>\n", 200)]);

        $this->artisan('disposable-guard:update')->assertFailed();

        $this->assertSame(3, $this->store()->count());
    }

    public function test_a_list_that_shrank_too_much_is_rejected_unless_forced(): void
    {
        $this->store()->replace(array_map(fn (int $i) => "old{$i}.com", range(1, 100)));

        Http::fake([self::SOURCE => Http::response($this->listOf(40), 200)]);

        $this->artisan('disposable-guard:update')
            ->expectsOutputToContain('Use --force to accept it')
            ->assertFailed();
        $this->assertSame(100, $this->store()->count());

        $this->artisan('disposable-guard:update --force')->assertSuccessful();
        $this->assertSame(40, $this->store()->count());
    }

    public function test_a_list_that_shrank_a_little_is_accepted(): void
    {
        $this->store()->replace(array_map(fn (int $i) => "old{$i}.com", range(1, 100)));

        Http::fake([self::SOURCE => Http::response($this->listOf(60), 200)]);

        $this->artisan('disposable-guard:update')->assertSuccessful();
        $this->assertSame(60, $this->store()->count());
    }

    public function test_a_server_error_fails_and_keeps_the_old_list(): void
    {
        $this->store()->replace(['a.com', 'b.com', 'c.com']);

        Http::fake([self::SOURCE => Http::response('down', 503)]);

        $this->artisan('disposable-guard:update')
            ->expectsOutputToContain('HTTP 503')
            ->assertFailed();

        $this->assertSame(3, $this->store()->count());
        Http::assertSentCount(3);
    }

    public function test_a_connection_failure_fails_and_keeps_the_old_list(): void
    {
        $this->store()->replace(['a.com', 'b.com', 'c.com']);

        Http::fake(fn () => throw new ConnectionException('Could not resolve host'));

        $this->artisan('disposable-guard:update')
            ->expectsOutputToContain('Could not resolve host')
            ->assertFailed();

        $this->assertSame(3, $this->store()->count());
    }

    public function test_a_missing_source_fails_without_a_request(): void
    {
        config(['disposable-guard.source' => '']);
        Http::fake();

        $this->artisan('disposable-guard:update')->assertFailed();

        Http::assertNothingSent();
    }

    public function test_invalid_lines_are_skipped_and_reported(): void
    {
        Http::fake([self::SOURCE => Http::response("a.com\nnot a domain\nb.com\nc.com\n", 200)]);

        $this->artisan('disposable-guard:update')
            ->expectsOutputToContain('Skipped 1 lines')
            ->assertSuccessful();

        $this->assertSame(3, $this->store()->count());
    }

    public function test_it_updates_the_database_store_and_remembers_the_version(): void
    {
        config(['disposable-guard.store' => 'database']);
        $this->createDomainsTable();

        Http::fakeSequence(self::SOURCE)
            ->push("mailinator.com\nyopmail.com\ntemp.io\n", 200, ['ETag' => '"v1"'])
            ->push('', 304);

        $this->artisan('disposable-guard:update')->assertSuccessful();
        $this->assertSame(3, DB::table('disposable_domains')->count());

        $this->artisan('disposable-guard:update')
            ->expectsOutputToContain('Already up to date (3 domains)')
            ->assertSuccessful();

        $this->assertTrue(DisposableGuard::isDisposable('a@x.yopmail.com'));
    }

    public function test_the_database_store_without_its_table_fails_cleanly(): void
    {
        config(['disposable-guard.store' => 'database']);
        Http::fake([self::SOURCE => Http::response($this->listOf(3), 200)]);

        $this->artisan('disposable-guard:update')
            ->expectsOutputToContain('Update failed')
            ->assertFailed();

        Http::assertNothingSent();
    }
}
