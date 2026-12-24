<?php

namespace NarimanGardi\DisposableGuard\Contracts;

interface DomainStore
{
    /**
     * Whether at least one of the given domains is in the list.
     *
     * @param  array<int, string>  $domains  normalized (lower case, ASCII) domains
     */
    public function containsAny(array $domains): bool;

    /**
     * Whether the list holds no domains at all (never downloaded, or wiped).
     */
    public function isEmpty(): bool;

    /**
     * Number of domains in the list.
     */
    public function count(): int;

    /**
     * The version marker (HTTP ETag) saved with the current list, if any.
     */
    public function version(): ?string;

    /**
     * Replace the whole list with the given domains.
     *
     * Readers must never observe a partially written list.
     *
     * @param  array<int, string>  $domains  normalized domains; duplicates and order do not matter
     * @param  string|null  $version  version marker (HTTP ETag) of the downloaded list
     * @return int number of domains now in the list
     */
    public function replace(array $domains, ?string $version = null): int;
}
