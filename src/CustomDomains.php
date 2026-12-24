<?php

namespace NarimanGardi\DisposableGuard;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use LogicException;
use NarimanGardi\DisposableGuard\Exceptions\DomainAlreadyExists;
use NarimanGardi\DisposableGuard\Exceptions\InvalidDomain;
use NarimanGardi\DisposableGuard\Models\CustomDomain;
use Throwable;

/**
 * Domains blocked or allowed by hand, e.g. from an admin panel. They live in
 * their own table: the list update never touches them, and nothing here can
 * touch the downloaded list.
 */
class CustomDomains
{
    public function __construct(
        protected CacheFactory $cache,
        protected Config $config,
    ) {
    }

    public function enabled(): bool
    {
        return (bool) $this->config->get('disposable-guard.custom.enabled', false);
    }

    /**
     * Always treat the domain as disposable.
     *
     * @param  Model|null  $by  who adds it; defaults to the authenticated user of the current guard
     *
     * @throws InvalidDomain|DomainAlreadyExists
     */
    public function block(string $domain, ?string $note = null, ?Model $by = null): CustomDomain
    {
        return $this->add($domain, CustomDomain::BLOCK, $note, $by);
    }

    /**
     * Never treat the domain as disposable, even when the downloaded list has it.
     *
     * @param  Model|null  $by  who adds it; defaults to the authenticated user of the current guard
     *
     * @throws InvalidDomain|DomainAlreadyExists
     */
    public function allow(string $domain, ?string $note = null, ?Model $by = null): CustomDomain
    {
        return $this->add($domain, CustomDomain::ALLOW, $note, $by);
    }

    /**
     * @param  string  $domain  a domain, or an email address whose domain is used
     * @param  string  $type  CustomDomain::BLOCK or CustomDomain::ALLOW
     *
     * @throws InvalidDomain|DomainAlreadyExists
     */
    public function add(string $domain, string $type, ?string $note = null, ?Model $by = null): CustomDomain
    {
        $this->ensureEnabled();

        $domain = CustomDomain::normalizeDomain($domain);

        if ($existing = $this->find($domain)) {
            throw $this->alreadyExists($existing);
        }

        $by ??= $this->currentActor();

        try {
            return CustomDomain::query()->create([
                'domain' => $domain,
                'type' => $type,
                'note' => $note === null || trim($note) === '' ? null : $note,
                'added_by_type' => $by?->getMorphClass(),
                'added_by_id' => $by?->getKey(),
            ]);
        } catch (QueryException $exception) {
            // Two requests adding the same domain at once: the unique index stops the second.
            if ($existing = $this->find($domain)) {
                throw $this->alreadyExists($existing);
            }

            throw $exception;
        }
    }

    /**
     * Delete the custom entry of the domain. Returns false when there is none.
     */
    public function remove(string $domain): bool
    {
        $this->ensureEnabled();

        try {
            $entry = $this->find($domain);
        } catch (InvalidDomain) {
            return false;
        }

        return $entry !== null && (bool) $entry->delete();
    }

    /**
     * @throws InvalidDomain
     */
    public function find(string $domain): ?CustomDomain
    {
        return CustomDomain::query()->where('domain', CustomDomain::normalizeDomain($domain))->first();
    }

    /**
     * Query the entries, e.g. to paginate them in an admin panel:
     * DisposableGuard::custom()->query()->with('addedBy')->latest()->paginate().
     *
     * @return Builder<CustomDomain>
     */
    public function query(): Builder
    {
        return CustomDomain::query();
    }

    /**
     * @return Collection<int, CustomDomain>
     */
    public function all(): Collection
    {
        return CustomDomain::query()->orderBy('domain')->get();
    }

    /**
     * The domains of one type, as used by the checker.
     *
     * @return array<int, string>
     */
    public function domains(string $type): array
    {
        return $this->lists()[$type] ?? [];
    }

    /**
     * Forget the cached entries. Done automatically when an entry is created
     * or deleted through the model; call it after changing the table directly.
     */
    public function flush(): void
    {
        try {
            $this->cacheStore()->forget($this->cacheKey());
        } catch (Throwable) {
            // The cached copy expires by itself.
        }
    }

    /**
     * @return array{block: array<int, string>, allow: array<int, string>}
     */
    protected function lists(): array
    {
        $ttl = (int) $this->config->get('disposable-guard.cache.ttl', 0);

        if ($ttl > 0 && is_array($cached = $this->cacheStore()->get($this->cacheKey()))) {
            return $cached;
        }

        $lists = [CustomDomain::BLOCK => [], CustomDomain::ALLOW => []];

        foreach (CustomDomain::query()->toBase()->get(['domain', 'type']) as $row) {
            $lists[$row->type][] = (string) $row->domain;
        }

        if ($ttl > 0) {
            $this->cacheStore()->put($this->cacheKey(), $lists, $ttl);
        }

        return $lists;
    }

    protected function currentActor(): ?Model
    {
        try {
            $user = app()->bound('auth') ? app('auth')->user() : null;
        } catch (Throwable) {
            return null;
        }

        return $user instanceof Model ? $user : null;
    }

    protected function alreadyExists(CustomDomain $existing): DomainAlreadyExists
    {
        return new DomainAlreadyExists(
            "[{$existing->domain}] is already on the custom list (as \"{$existing->type}\"). Remove it first to change it."
        );
    }

    protected function ensureEnabled(): void
    {
        if (! $this->enabled()) {
            throw new LogicException(
                'Custom domains are disabled. Publish and run the "disposable-guard-custom-migrations" migration, then set disposable-guard.custom.enabled to true.'
            );
        }
    }

    protected function cacheStore()
    {
        return $this->cache->store($this->config->get('disposable-guard.cache.store'));
    }

    protected function cacheKey(): string
    {
        return $this->config->get('disposable-guard.cache.prefix', 'disposable-guard:').'custom-lists';
    }
}
