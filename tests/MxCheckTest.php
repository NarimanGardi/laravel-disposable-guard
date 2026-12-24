<?php

namespace NarimanGardi\DisposableGuard\Tests;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use NarimanGardi\DisposableGuard\Contracts\DomainStore;
use NarimanGardi\DisposableGuard\DisposableGuard;
use NarimanGardi\DisposableGuard\MxLookup;
use NarimanGardi\DisposableGuard\Rules\NotDisposable;
use RuntimeException;

class MxCheckTest extends TestCase
{
    /** @var array<string, array<int, string>|\Throwable> */
    public array $dns = [
        'fresh-front.net' => ['MX.SMTP.IS.'],
        'another-front.org' => ['in.mail.tm'],
        'company.com' => ['aspmx.l.google.com', 'alt1.aspmx.l.google.com'],
        'yandex-hosted.ru' => ['mx.yandex.net'],
        'no-mail.com' => [],
    ];

    /** @var array<int, string> */
    public array $queried = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['disposable-guard.mx.servers' => ['smtp.is', 'Mail.TM']]);

        $test = $this;

        $this->app->singleton(MxLookup::class, fn ($app) => new class($app['cache']->store(), 86400, 'disposable-guard:', $test) extends MxLookup
        {
            public function __construct($cache, int $ttl, string $prefix, protected MxCheckTest $test)
            {
                parent::__construct($cache, $ttl, $prefix);
            }

            protected function query(string $domain): array
            {
                $this->test->queried[] = $domain;
                $answer = $this->test->dns[$domain] ?? [];

                if ($answer instanceof \Throwable) {
                    throw $answer;
                }

                return array_map(fn (string $target) => ['type' => 'MX', 'target' => $target, 'pri' => 10], $answer);
            }
        });

        $this->app->make(DomainStore::class)->replace(['mailinator.com', 'yandex.net', 'yopmail.com']);
    }

    protected function guard(): DisposableGuard
    {
        return $this->app->make(DisposableGuard::class);
    }

    public function test_it_is_off_by_default_and_does_no_dns_lookup(): void
    {
        $this->assertFalse($this->guard()->isDisposable('a@fresh-front.net'));
        $this->assertSame([], $this->queried);
    }

    public function test_a_domain_whose_mail_server_is_a_known_throwaway_server_is_flagged(): void
    {
        $this->assertTrue($this->guard()->isDisposable('a@fresh-front.net', true));
        $this->assertTrue($this->guard()->isDisposable('a@another-front.org', true));
    }

    public function test_domains_with_regular_or_no_mail_servers_pass(): void
    {
        $this->assertFalse($this->guard()->isDisposable('a@company.com', true));
        $this->assertFalse($this->guard()->isDisposable('a@no-mail.com', true));
        $this->assertFalse($this->guard()->isDisposable('a@unknown-to-dns.com', true));
    }

    public function test_it_can_be_enabled_for_every_check_in_config_and_disabled_per_call(): void
    {
        config(['disposable-guard.mx.enabled' => true]);

        $this->assertTrue($this->guard()->isDisposable('a@fresh-front.net'));
        $this->assertFalse($this->guard()->isDisposable('a@another-front.org', false));
    }

    public function test_listed_domains_are_flagged_without_a_dns_lookup(): void
    {
        $this->assertTrue($this->guard()->isDisposable('a@mailinator.com', true));
        $this->assertSame([], $this->queried);
    }

    public function test_allowed_domains_are_never_looked_up(): void
    {
        config(['disposable-guard.allow' => ['fresh-front.net']]);

        $this->assertFalse($this->guard()->isDisposable('a@fresh-front.net', true));
        $this->assertSame([], $this->queried);
    }

    public function test_mail_servers_are_not_compared_with_the_list_by_default(): void
    {
        $this->assertFalse($this->guard()->isDisposable('a@yandex-hosted.ru', true));
    }

    public function test_mail_servers_can_be_compared_with_the_list(): void
    {
        config(['disposable-guard.mx.match_list' => true]);

        $this->assertTrue($this->guard()->isDisposable('a@yandex-hosted.ru', true));
        $this->assertFalse($this->guard()->isDisposable('a@company.com', true));
    }

    public function test_mail_servers_under_an_allowed_domain_are_ignored(): void
    {
        config(['disposable-guard.mx.match_list' => true, 'disposable-guard.allow' => ['yandex.net', 'smtp.is']]);

        $this->assertFalse($this->guard()->isDisposable('a@yandex-hosted.ru', true));
        $this->assertFalse($this->guard()->isDisposable('a@fresh-front.net', true));
        $this->assertTrue($this->guard()->isDisposable('a@another-front.org', true));
    }

    public function test_mail_server_parents_match_even_when_subdomain_matching_is_off(): void
    {
        config(['disposable-guard.include_subdomains' => false]);

        $this->assertTrue($this->guard()->isDisposable('a@fresh-front.net', true));
    }

    public function test_a_similar_looking_mail_server_does_not_match(): void
    {
        $this->dns['lookalike.com'] = ['mx.notsmtp.is', 'smtp.is.example.com'];

        $this->assertFalse($this->guard()->isDisposable('a@lookalike.com', true));
    }

    public function test_dns_answers_and_verdicts_are_cached(): void
    {
        $this->guard()->isDisposable('a@fresh-front.net', true);
        $this->guard()->isDisposable('b@fresh-front.net', true);
        $this->guard()->isDisposable('c@company.com', true);
        $this->guard()->isDisposable('d@company.com', true);

        $this->assertSame(['fresh-front.net', 'company.com'], $this->queried);
    }

    public function test_dns_answers_stay_cached_when_result_caching_is_off(): void
    {
        config(['disposable-guard.cache.ttl' => 0]);

        $this->assertTrue($this->guard()->isDisposable('a@fresh-front.net', true));
        $this->assertTrue($this->guard()->isDisposable('b@fresh-front.net', true));

        $this->assertSame(['fresh-front.net'], $this->queried);
    }

    public function test_a_failing_lookup_lets_the_address_through_and_warns(): void
    {
        Log::spy();
        $this->dns['broken.com'] = new RuntimeException('resolver exploded');

        $this->assertFalse($this->guard()->isDisposable('a@broken.com', true));

        Log::shouldHaveReceived('warning')->once();
    }

    public function test_the_rule_object_opts_in_with_mx(): void
    {
        $data = ['email' => 'a@fresh-front.net'];

        $this->assertTrue(Validator::make($data, ['email' => [new NotDisposable]])->passes());
        $this->assertTrue(Validator::make($data, ['email' => [(new NotDisposable)->mx()]])->fails());

        config(['disposable-guard.mx.enabled' => true]);

        $this->assertTrue(Validator::make(['email' => 'a@another-front.org'], ['email' => [(new NotDisposable)->mx(false)]])->passes());
    }

    public function test_the_string_rule_opts_in_with_the_mx_parameter(): void
    {
        $data = ['email' => 'a@fresh-front.net'];

        $this->assertTrue(Validator::make($data, ['email' => 'email|not_disposable'])->passes());

        $validator = Validator::make($data, ['email' => 'email|not_disposable:mx']);

        $this->assertTrue($validator->fails());
        $this->assertSame(
            'This email address is not allowed. Please use a valid, non-disposable email.',
            $validator->errors()->first('email')
        );
    }

    public function test_the_lookup_normalizes_and_deduplicates_hosts_and_caches_empty_answers_briefly(): void
    {
        $this->dns['mixed.com'] = ['MX.Example.COM.', 'mx.example.com'];
        $lookup = $this->app->make(MxLookup::class);

        $this->assertSame(['mx.example.com'], $lookup->hosts('mixed.com'));
        $this->assertSame([], $lookup->hosts('no-mail.com'));

        $this->travel(6)->minutes();
        $lookup->hosts('mixed.com');
        $lookup->hosts('no-mail.com');

        $this->assertSame(['mixed.com', 'no-mail.com', 'no-mail.com'], $this->queried);
    }
}
