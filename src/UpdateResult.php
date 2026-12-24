<?php

namespace NarimanGardi\DisposableGuard;

class UpdateResult
{
    public function __construct(
        /** True when a new list was stored, false when the source had not changed. */
        public readonly bool $updated,
        /** Domains in the list after the run. */
        public readonly int $count,
        /** Domains in the list before the run. */
        public readonly int $previousCount,
        /** Lines of the download that were not valid domains. */
        public readonly int $skipped = 0,
    ) {
    }
}
