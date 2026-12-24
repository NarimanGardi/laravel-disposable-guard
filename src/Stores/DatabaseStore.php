<?php

namespace NarimanGardi\DisposableGuard\Stores;

use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use NarimanGardi\DisposableGuard\Contracts\DomainStore;

/**
 * Keeps the list in a database table, so every server of the application
 * shares one copy.
 */
class DatabaseStore implements DomainStore
{
    protected const CHUNK = 500;

    public function __construct(
        protected ConnectionResolverInterface $database,
        protected ?string $connection,
        protected string $table,
        protected ?CacheRepository $cache = null,
        protected string $cachePrefix = 'disposable-guard:',
    ) {
    }

    public function containsAny(array $domains): bool
    {
        if ($domains === []) {
            return false;
        }

        return $this->table()->whereIn('domain', array_values($domains))->exists();
    }

    public function isEmpty(): bool
    {
        return ! $this->table()->exists();
    }

    public function count(): int
    {
        return (int) $this->table()->count();
    }

    public function version(): ?string
    {
        $version = $this->cache?->get($this->versionKey());

        return is_string($version) && $version !== '' ? $version : null;
    }

    /**
     * Applies only the difference with the current rows, so the table is
     * never empty while an update runs.
     */
    public function replace(array $domains, ?string $version = null): int
    {
        $wanted = [];

        foreach ($domains as $domain) {
            if (($domain = (string) $domain) !== '') {
                $wanted[$domain] = true;
            }
        }

        $current = [];

        foreach ($this->table()->pluck('domain') as $domain) {
            $current[(string) $domain] = true;
        }

        $add = array_map('strval', array_keys(array_diff_key($wanted, $current)));
        $remove = array_map('strval', array_keys(array_diff_key($current, $wanted)));

        foreach (array_chunk($add, static::CHUNK) as $chunk) {
            $this->table()->insertOrIgnore(
                array_map(fn (string $domain) => ['domain' => $domain], $chunk)
            );
        }

        foreach (array_chunk($remove, static::CHUNK) as $chunk) {
            $this->table()->whereIn('domain', $chunk)->delete();
        }

        // The marker is only an optimisation: if the cache loses it, the next
        // update downloads the list again and finds nothing to change.
        if ($version === null || $version === '') {
            $this->cache?->forget($this->versionKey());
        } else {
            $this->cache?->forever($this->versionKey(), $version);
        }

        return count($wanted);
    }

    protected function versionKey(): string
    {
        return $this->cachePrefix.'version:'.md5(($this->connection ?? 'default').'|'.$this->table);
    }

    protected function table(): Builder
    {
        return $this->database->connection($this->connection)->table($this->table);
    }
}
