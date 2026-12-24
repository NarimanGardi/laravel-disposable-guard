<?php

namespace NarimanGardi\DisposableGuard;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Facades\Http;
use NarimanGardi\DisposableGuard\Contracts\DomainStore;
use NarimanGardi\DisposableGuard\Exceptions\UpdateFailed;
use Throwable;

class DomainListUpdater
{
    public function __construct(
        protected DomainStore $store,
        protected Config $config,
    ) {
    }

    /**
     * Download the list and store it.
     *
     * The stored list is only touched when the download passes every check,
     * so a failed update always leaves the previous list in place.
     *
     * @param  bool  $force  download even if the source reports no change, and skip the shrink check
     *
     * @throws UpdateFailed
     */
    public function update(bool $force = false): UpdateResult
    {
        $source = (string) $this->config->get('disposable-guard.source');

        if ($source === '') {
            throw new UpdateFailed('No source URL is configured (disposable-guard.source).');
        }

        $previousCount = $this->store->count();
        $knownVersion = $force || $previousCount === 0 ? null : $this->store->version();

        try {
            $response = Http::timeout(60)
                ->connectTimeout(10)
                ->retry(3, 1000, throw: false)
                ->withUserAgent('laravel-disposable-guard')
                ->withHeaders($knownVersion === null ? [] : ['If-None-Match' => $knownVersion])
                ->get($source);
        } catch (Throwable $exception) {
            throw new UpdateFailed("Could not download the list from [{$source}]: ".$exception->getMessage(), 0, $exception);
        }

        if ($response->status() === 304) {
            return new UpdateResult(false, $previousCount, $previousCount);
        }

        if (! $response->successful()) {
            throw new UpdateFailed("Could not download the list from [{$source}]: HTTP ".$response->status().'.');
        }

        ['domains' => $domains, 'skipped' => $skipped] = DomainListParser::parse($response->body());

        $this->guardSize(count($domains), $previousCount, $force);

        $version = $response->header('ETag');

        $count = $this->store->replace($domains, $version === '' ? null : $version);

        return new UpdateResult(true, $count, $previousCount, $skipped);
    }

    protected function guardSize(int $count, int $previousCount, bool $force): void
    {
        $minimum = (int) $this->config->get('disposable-guard.min_domains', 0);

        if ($count < $minimum) {
            throw new UpdateFailed(
                "The downloaded list has {$count} valid domains, fewer than the required {$minimum} (disposable-guard.min_domains). The previous list was kept."
            );
        }

        $maxShrink = (float) $this->config->get('disposable-guard.max_shrink_percent', 100);

        if (! $force && $previousCount > 0 && $count < $previousCount * (1 - $maxShrink / 100)) {
            throw new UpdateFailed(
                "The downloaded list has {$count} domains, more than {$maxShrink}% fewer than the current {$previousCount}. The previous list was kept. Use --force to accept it."
            );
        }
    }
}
