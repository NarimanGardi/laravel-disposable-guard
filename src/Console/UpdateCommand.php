<?php

namespace NarimanGardi\DisposableGuard\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use NarimanGardi\DisposableGuard\DomainListUpdater;
use Throwable;

class UpdateCommand extends Command
{
    protected $signature = 'disposable-guard:update
                            {--force : Download even if the source reports no change, and accept a much smaller list}';

    protected $description = 'Download the latest disposable email domain list';

    public function handle(DomainListUpdater $updater): int
    {
        try {
            $result = $updater->update((bool) $this->option('force'));
        } catch (Throwable $exception) {
            // Covers a rejected download as well as a broken store, e.g. the
            // database table not being migrated yet.
            Log::error('[disposable-guard] Update failed: '.$exception->getMessage());
            $this->error('Update failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        if (! $result->updated) {
            $this->info("Already up to date ({$result->count} domains).");

            return self::SUCCESS;
        }

        $this->info("Disposable domain list updated: {$result->count} domains (was {$result->previousCount}).");

        if ($result->skipped > 0) {
            $this->line("Skipped {$result->skipped} lines that were not valid domains.");
        }

        return self::SUCCESS;
    }
}
