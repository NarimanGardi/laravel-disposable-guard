<?php

namespace NarimanGardi\DisposableGuard;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Facades\Log;
use NarimanGardi\DisposableGuard\Contracts\DomainStore;
use Throwable;

class DisposableGuard
{
    public function __construct(
        protected DomainStore $store,
        protected CacheFactory $cache,
        protected Config $config,
        protected ?MxLookup $mxLookup = null,
        protected ?CustomDomains $custom = null,
    ) {
    }

    /**
     * Domains blocked or allowed by hand, e.g. from an admin panel.
     */
    public function custom(): CustomDomains
    {
        return $this->custom ??= app(CustomDomains::class);
    }

    /**
     * Whether the email address belongs to a disposable email service.
     *
     * Anything that is not an email address (no "@") is not disposable: use
     * the "email" validation rule to reject malformed input.
     *
     * @param  bool|null  $checkMx  also inspect the domain's mail servers; null follows the "mx.enabled" setting
     */
    public function isDisposable(?string $email, ?bool $checkMx = null): bool
    {
        $position = strrpos((string) $email, '@');

        if ($position === false) {
            return false;
        }

        return $this->isDisposableDomain(substr((string) $email, $position + 1), $checkMx);
    }

    public function isNotDisposable(?string $email, ?bool $checkMx = null): bool
    {
        return ! $this->isDisposable($email, $checkMx);
    }

    /**
     * Whether the domain (without "@") belongs to a disposable email service.
     *
     * @param  bool|null  $checkMx  also inspect the domain's mail servers; null follows the "mx.enabled" setting
     */
    public function isDisposableDomain(?string $domain, ?bool $checkMx = null): bool
    {
        $domain = static::normalize((string) $domain);

        if ($domain === '') {
            return false;
        }

        $candidates = $this->candidates($domain);

        // Allowed domains always win, blocked ones come second. Both combine
        // the config with the custom entries and apply immediately.
        if (array_intersect($candidates, $this->allowedDomains()) !== []) {
            return false;
        }

        if (array_intersect($candidates, $this->blockedDomains()) !== []) {
            return true;
        }

        if ($this->isListed($domain, $candidates)) {
            return true;
        }

        return ($checkMx ?? (bool) $this->config->get('disposable-guard.mx.enabled', false))
            && $this->usesDisposableMailServer($domain);
    }

    /**
     * Lower case, trimmed, without trailing dot, international names as punycode.
     */
    public static function normalize(string $domain): string
    {
        $domain = rtrim(mb_strtolower(trim($domain), 'UTF-8'), '.');

        if ($domain !== '' && preg_match('/[^\x00-\x7F]/', $domain) === 1 && function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($domain, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);

            if (is_string($ascii) && $ascii !== '') {
                $domain = strtolower($ascii);
            }
        }

        return $domain;
    }

    /**
     * The domain itself and, when subdomains are included, its parent
     * domains down to two labels: "a.b.example.com" also yields
     * "b.example.com" and "example.com".
     *
     * @return array<int, string>
     */
    protected function candidates(string $domain, bool $alwaysIncludeParents = false): array
    {
        if (! $alwaysIncludeParents && ! $this->config->get('disposable-guard.include_subdomains', true)) {
            return [$domain];
        }

        $labels = explode('.', $domain);
        $candidates = [$domain];

        for ($index = 1; $index <= count($labels) - 2; $index++) {
            $candidates[] = implode('.', array_slice($labels, $index));
        }

        return $candidates;
    }

    /**
     * @param  array<int, string>  $candidates
     */
    protected function isListed(string $domain, array $candidates): bool
    {
        $ttl = (int) $this->config->get('disposable-guard.cache.ttl', 0);
        $key = $this->cacheKey('domain:'.$domain);

        try {
            if ($ttl > 0 && ($cached = $this->cacheStore()->get($key)) !== null) {
                return (bool) $cached;
            }

            $listed = $this->store->containsAny($candidates);

            if (! $listed && $this->store->isEmpty()) {
                // No list yet: let the address through, and do not cache the
                // answer so it is checked for real once the list arrives.
                $this->warn('The disposable domain list is empty, so no address can be flagged. Run "php artisan disposable-guard:update".');

                return false;
            }

            if ($ttl > 0) {
                $this->cacheStore()->put($key, $listed ? 1 : 0, $ttl);
            }

            return $listed;
        } catch (Throwable $exception) {
            // A broken store or cache must never take registration down.
            $this->warn('The disposable domain check failed and was skipped: '.$exception->getMessage());

            return false;
        }
    }

    /**
     * Throwaway services register new domains all the time but keep the same
     * mail servers. A domain is flagged when one of its mail servers is, or is
     * under, a configured throwaway mail server (or a listed domain, when
     * "mx.match_list" is on).
     */
    protected function usesDisposableMailServer(string $domain): bool
    {
        if ($this->mxLookup === null) {
            return false;
        }

        $ttl = (int) $this->config->get('disposable-guard.cache.ttl', 0);
        $key = $this->cacheKey('mx-verdict:'.$domain);

        try {
            if ($ttl > 0 && ($cached = $this->cacheStore()->get($key)) !== null) {
                return (bool) $cached;
            }

            $allowed = $this->allowedDomains();
            $candidates = [];

            foreach ($this->mxLookup->hosts($domain) as $host) {
                // "mx1.mail.example.com" is checked as itself, "mail.example.com" and "example.com".
                $hostCandidates = $this->candidates(static::normalize($host), true);

                if (array_intersect($hostCandidates, $allowed) === []) {
                    $candidates = array_merge($candidates, $hostCandidates);
                }
            }

            $candidates = array_values(array_unique($candidates));

            $disposable = $candidates !== [] && (
                array_intersect($candidates, $this->configuredDomains('mx.servers')) !== []
                || ($this->config->get('disposable-guard.mx.match_list', false) && $this->store->containsAny($candidates))
            );

            if ($ttl > 0) {
                $this->cacheStore()->put($key, $disposable ? 1 : 0, $ttl);
            }

            return $disposable;
        } catch (Throwable $exception) {
            $this->warn('The mail server check failed and was skipped: '.$exception->getMessage());

            return false;
        }
    }

    /**
     * @return array<int, string>
     */
    protected function allowedDomains(): array
    {
        return array_merge($this->configuredDomains('allow'), $this->customDomains('allow'));
    }

    /**
     * @return array<int, string>
     */
    protected function blockedDomains(): array
    {
        return array_merge($this->configuredDomains('block'), $this->customDomains('block'));
    }

    /**
     * @return array<int, string>
     */
    protected function customDomains(string $type): array
    {
        if ($this->custom === null || ! $this->custom->enabled()) {
            return [];
        }

        try {
            return $this->custom->domains($type);
        } catch (Throwable $exception) {
            // E.g. the table was not migrated: carry on without the custom entries.
            $this->warn('The custom domains could not be read and were skipped: '.$exception->getMessage());

            return [];
        }
    }

    /**
     * @return array<int, string>
     */
    protected function configuredDomains(string $key): array
    {
        return array_map(
            fn ($domain) => static::normalize((string) $domain),
            (array) $this->config->get('disposable-guard.'.$key, [])
        );
    }

    protected function cacheStore(): CacheRepository
    {
        return $this->cache->store($this->config->get('disposable-guard.cache.store'));
    }

    protected function cacheKey(string $suffix): string
    {
        return $this->config->get('disposable-guard.cache.prefix', 'disposable-guard:').$suffix;
    }

    /**
     * Log a warning, at most once every five minutes per message kind.
     */
    protected function warn(string $message): void
    {
        try {
            if (! $this->cacheStore()->add($this->cacheKey('warned:'.md5($message)), 1, 300)) {
                return;
            }
        } catch (Throwable) {
            // Cache unavailable: log anyway.
        }

        Log::warning('[disposable-guard] '.$message);
    }
}
