<?php

namespace NarimanGardi\DisposableGuard\Tests;

use Illuminate\Support\Facades\Log;
use NarimanGardi\DisposableGuard\Contracts\DomainStore;
use NarimanGardi\DisposableGuard\DisposableGuard;
use NarimanGardi\DisposableGuard\Facades\DisposableGuard as DisposableGuardFacade;
use NarimanGardi\DisposableGuard\Stores\DatabaseStore;
use NarimanGardi\DisposableGuard\Stores\FileStore;
use RuntimeException;

class DisposableGuardTest extends TestCase
{
    protected function guard(array $domains = ['mailinator.com', 'yopmail.com']): DisposableGuard
    {
        $this->app->make(DomainStore::class)->replace($domains);

        return $this->app->make(DisposableGuard::class);
    }

    public function test_it_flags_listed_domains_and_passes_others(): void
    {
        $guard = $this->guard();

        $this->assertTrue($guard->isDisposable('someone@mailinator.com'));
        $this->assertTrue($guard->isDisposable('someone@yopmail.com'));
        $this->assertFalse($guard->isDisposable('someone@gmail.com'));
        $this->assertTrue($guard->isNotDisposable('someone@gmail.com'));
        $this->assertFalse($guard->isNotDisposable('someone@mailinator.com'));
    }

    public function test_it_normalizes_case_whitespace_and_trailing_dots(): void
    {
        $guard = $this->guard();

        $this->assertTrue($guard->isDisposable('  Someone@MailiNator.COM '));
        $this->assertTrue($guard->isDisposable('someone@mailinator.com.'));
        $this->assertTrue($guard->isDisposableDomain(' MAILINATOR.com'));
    }

    public function test_only_the_part_after_the_last_at_sign_counts(): void
    {
        $guard = $this->guard();

        $this->assertTrue($guard->isDisposable('"a@gmail.com"@mailinator.com'));
        $this->assertFalse($guard->isDisposable('mailinator.com@gmail.com'));
    }

    public function test_input_that_is_not_an_email_is_not_disposable(): void
    {
        $guard = $this->guard();

        foreach ([null, '', 'mailinator.com', 'someone@', '@', '   '] as $value) {
            $this->assertFalse($guard->isDisposable($value), var_export($value, true));
        }

        $this->assertFalse($guard->isDisposableDomain(null));
        $this->assertFalse($guard->isDisposableDomain(''));
    }

    public function test_subdomains_of_listed_domains_are_flagged_by_default(): void
    {
        $guard = $this->guard();

        $this->assertTrue($guard->isDisposable('a@inbox.mailinator.com'));
        $this->assertTrue($guard->isDisposable('a@deep.er.inbox.mailinator.com'));
        $this->assertFalse($guard->isDisposable('a@mailinator.com.example.org'));
        $this->assertFalse($guard->isDisposable('a@notmailinator.com'));
    }

    public function test_a_bare_top_level_domain_is_never_used_as_a_parent(): void
    {
        $guard = $this->guard(['com', 'mailinator.com']);

        $this->assertFalse($guard->isDisposable('a@gmail.com'));
    }

    public function test_subdomain_matching_can_be_turned_off(): void
    {
        config(['disposable-guard.include_subdomains' => false]);
        $guard = $this->guard();

        $this->assertFalse($guard->isDisposable('a@inbox.mailinator.com'));
        $this->assertTrue($guard->isDisposable('a@mailinator.com'));
    }

    public function test_the_allowlist_wins_over_the_list_and_the_blocklist(): void
    {
        config([
            'disposable-guard.allow' => ['Mailinator.com', 'both.com'],
            'disposable-guard.block' => ['both.com'],
        ]);
        $guard = $this->guard();

        $this->assertFalse($guard->isDisposable('a@mailinator.com'));
        $this->assertFalse($guard->isDisposable('a@inbox.mailinator.com'));
        $this->assertFalse($guard->isDisposable('a@both.com'));
        $this->assertTrue($guard->isDisposable('a@yopmail.com'));
    }

    public function test_the_blocklist_adds_domains(): void
    {
        config(['disposable-guard.block' => ['Custom-Temp.io']]);
        $guard = $this->guard();

        $this->assertTrue($guard->isDisposable('a@custom-temp.io'));
        $this->assertTrue($guard->isDisposable('a@x.custom-temp.io'));
    }

    public function test_the_blocklist_works_while_the_downloaded_list_is_empty(): void
    {
        config(['disposable-guard.block' => ['custom-temp.io']]);
        $guard = $this->guard([]);

        $this->assertTrue($guard->isDisposable('a@custom-temp.io'));
    }

    public function test_international_domains_are_compared_as_punycode(): void
    {
        if (! function_exists('idn_to_ascii')) {
            $this->markTestSkipped('ext-intl is not installed.');
        }

        $guard = $this->guard(['xn--mnchen-3ya.de']);

        $this->assertSame('xn--mnchen-3ya.de', DisposableGuard::normalize('MÜNCHEN.de'));
        $this->assertTrue($guard->isDisposable('a@münchen.de'));
        $this->assertTrue($guard->isDisposable('a@xn--mnchen-3ya.de'));
    }

    public function test_results_are_cached(): void
    {
        $guard = $this->guard();
        $this->assertTrue($guard->isDisposable('a@mailinator.com'));
        $this->assertFalse($guard->isDisposable('a@gmail.com'));

        $this->app->make(DomainStore::class)->replace(['gmail.com']);

        $this->assertTrue($guard->isDisposable('a@mailinator.com'));
        $this->assertFalse($guard->isDisposable('a@gmail.com'));
    }

    public function test_caching_can_be_turned_off(): void
    {
        config(['disposable-guard.cache.ttl' => 0]);
        $guard = $this->guard();
        $this->assertTrue($guard->isDisposable('a@mailinator.com'));

        $this->app->make(DomainStore::class)->replace(['gmail.com']);

        $this->assertFalse($guard->isDisposable('a@mailinator.com'));
        $this->assertTrue($guard->isDisposable('a@gmail.com'));
    }

    public function test_an_empty_list_lets_addresses_through_warns_once_and_is_not_cached(): void
    {
        Log::spy();
        $guard = $this->guard([]);

        $this->assertFalse($guard->isDisposable('a@mailinator.com'));
        $this->assertFalse($guard->isDisposable('b@mailinator.com'));

        Log::shouldHaveReceived('warning')->once();

        $this->app->make(DomainStore::class)->replace(['mailinator.com']);

        $this->assertTrue($guard->isDisposable('a@mailinator.com'));
    }

    public function test_a_failing_store_lets_addresses_through_and_warns(): void
    {
        Log::spy();

        $this->app->instance(DomainStore::class, new class implements DomainStore
        {
            public function containsAny(array $domains): bool
            {
                throw new RuntimeException('database is down');
            }

            public function isEmpty(): bool
            {
                return false;
            }

            public function count(): int
            {
                return 0;
            }

            public function version(): ?string
            {
                return null;
            }

            public function replace(array $domains, ?string $version = null): int
            {
                return 0;
            }
        });

        $this->assertFalse($this->app->make(DisposableGuard::class)->isDisposable('a@mailinator.com'));

        Log::shouldHaveReceived('warning')->once();
    }

    public function test_the_database_store_without_its_table_lets_addresses_through(): void
    {
        Log::spy();
        config(['disposable-guard.store' => 'database']);

        $this->assertFalse($this->app->make(DisposableGuard::class)->isDisposable('a@mailinator.com'));

        Log::shouldHaveReceived('warning')->once();
    }

    public function test_the_store_is_chosen_from_config(): void
    {
        $this->assertInstanceOf(FileStore::class, $this->app->make(DomainStore::class));

        $this->app->forgetInstance(DomainStore::class);
        config(['disposable-guard.store' => 'database']);

        $this->assertInstanceOf(DatabaseStore::class, $this->app->make(DomainStore::class));
    }

    public function test_an_unknown_store_is_rejected(): void
    {
        config(['disposable-guard.store' => 'redis']);

        $this->expectException(\InvalidArgumentException::class);

        $this->app->make(DomainStore::class);
    }

    public function test_it_works_end_to_end_with_the_database_store(): void
    {
        config(['disposable-guard.store' => 'database']);
        $this->createDomainsTable();

        $guard = $this->guard();

        $this->assertTrue($guard->isDisposable('a@inbox.mailinator.com'));
        $this->assertFalse($guard->isDisposable('a@gmail.com'));
    }

    public function test_the_facade_and_the_singleton_are_the_same_object(): void
    {
        $this->guard();

        $this->assertTrue(DisposableGuardFacade::isDisposable('a@mailinator.com'));
        $this->assertSame($this->app->make(DisposableGuard::class), DisposableGuardFacade::getFacadeRoot());
    }
}
