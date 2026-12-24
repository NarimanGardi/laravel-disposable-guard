<?php

namespace NarimanGardi\DisposableGuard;

use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Throwable;

/**
 * Finds the mail servers (MX hosts) of a domain, with the answer cached.
 */
class MxLookup
{
    /** Seconds an empty or failed answer is cached, so a DNS hiccup is retried soon. */
    protected const EMPTY_TTL = 300;

    public function __construct(
        protected CacheRepository $cache,
        protected int $ttl = 86400,
        protected string $cachePrefix = 'disposable-guard:',
    ) {
    }

    /**
     * Mail server host names of the domain: lower case, without trailing dot.
     * Empty when the domain has none or DNS does not answer.
     *
     * @return array<int, string>
     */
    public function hosts(string $domain): array
    {
        $key = $this->cachePrefix.'mx:'.$domain;

        try {
            if (is_array($cached = $this->cache->get($key))) {
                return $cached;
            }
        } catch (Throwable) {
            // Cache unavailable: look it up.
        }

        $hosts = [];

        foreach ($this->query($domain) as $record) {
            $host = strtolower(rtrim((string) ($record['target'] ?? ''), '.'));

            if (($record['type'] ?? 'MX') === 'MX' && $host !== '') {
                $hosts[$host] = true;
            }
        }

        $hosts = array_map('strval', array_keys($hosts));

        try {
            $this->cache->put($key, $hosts, $hosts === [] ? min(static::EMPTY_TTL, max(1, $this->ttl)) : max(1, $this->ttl));
        } catch (Throwable) {
            // Not being able to cache must not break the check.
        }

        return $hosts;
    }

    /**
     * Raw MX records in the shape of dns_get_record().
     *
     * @return array<int, array<string, mixed>>
     */
    protected function query(string $domain): array
    {
        // The trailing dot stops the resolver from appending search domains.
        $records = @dns_get_record($domain.'.', DNS_MX);

        return is_array($records) ? $records : [];
    }
}
