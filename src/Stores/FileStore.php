<?php

namespace NarimanGardi\DisposableGuard\Stores;

use NarimanGardi\DisposableGuard\Contracts\DomainStore;
use RuntimeException;

/**
 * Keeps the list as a byte-sorted text file, one domain per line, and looks
 * domains up with a binary search on the file. A lookup reads a handful of
 * lines instead of loading the whole list into memory.
 */
class FileStore implements DomainStore
{
    public function __construct(protected string $path)
    {
    }

    public function containsAny(array $domains): bool
    {
        if ($domains === [] || ! is_file($this->path)) {
            return false;
        }

        $handle = @fopen($this->path, 'rb');

        if ($handle === false) {
            return false;
        }

        try {
            $size = (int) (fstat($handle)['size'] ?? 0);

            foreach ($domains as $domain) {
                if ($this->search($handle, $size, (string) $domain)) {
                    return true;
                }
            }

            return false;
        } finally {
            fclose($handle);
        }
    }

    public function isEmpty(): bool
    {
        clearstatcache(true, $this->path);

        return ! is_file($this->path) || filesize($this->path) === 0;
    }

    public function count(): int
    {
        if ($this->isEmpty()) {
            return 0;
        }

        $handle = fopen($this->path, 'rb');
        $count = 0;

        while (($chunk = fread($handle, 1 << 16)) !== false && $chunk !== '') {
            $count += substr_count($chunk, "\n");
        }

        fclose($handle);

        return $count;
    }

    public function version(): ?string
    {
        $version = is_file($this->versionPath()) ? @file_get_contents($this->versionPath()) : false;

        return is_string($version) && trim($version) !== '' ? trim($version) : null;
    }

    public function replace(array $domains, ?string $version = null): int
    {
        $domains = array_values(array_unique(array_filter(
            array_map('strval', $domains),
            fn (string $domain) => $domain !== ''
        )));

        // Byte order, so it matches the strcmp() used by the search.
        sort($domains, SORT_STRING);

        $directory = dirname($this->path);

        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new RuntimeException("Unable to create directory [{$directory}].");
        }

        // Write next to the target, then rename: a rename on the same
        // filesystem is atomic, so readers see the old or the new list.
        $temporary = $this->path.'.'.bin2hex(random_bytes(6)).'.tmp';
        $contents = $domains === [] ? '' : implode("\n", $domains)."\n";

        if (file_put_contents($temporary, $contents, LOCK_EX) === false) {
            throw new RuntimeException("Unable to write [{$temporary}].");
        }

        if (! rename($temporary, $this->path)) {
            @unlink($temporary);

            throw new RuntimeException("Unable to move the list into place at [{$this->path}].");
        }

        clearstatcache(true, $this->path);

        // The marker lives next to the list, so each server tracks its own copy.
        if ($version === null || $version === '') {
            @unlink($this->versionPath());
        } else {
            file_put_contents($this->versionPath(), $version, LOCK_EX);
        }

        return count($domains);
    }

    protected function versionPath(): string
    {
        return $this->path.'.version';
    }

    /**
     * Binary search over byte offsets.
     *
     * Invariant: if the domain is in the file, its line starts in [$low, $high).
     *
     * @param  resource  $handle
     */
    protected function search($handle, int $size, string $domain): bool
    {
        $low = 0;
        $high = $size;

        while ($low < $high) {
            $middle = intdiv($low + $high, 2);

            // Move to the first line that starts at or after $middle. Seeking
            // one byte earlier and dropping the rest of that line lands on
            // $middle itself when $middle is already a line start.
            if ($middle === 0) {
                fseek($handle, 0);
            } else {
                fseek($handle, $middle - 1);
                fgets($handle);
            }

            $line = fgets($handle);

            if ($line === false) {
                $high = $middle;

                continue;
            }

            $comparison = strcmp(rtrim($line, "\r\n"), $domain);

            if ($comparison === 0) {
                return true;
            }

            if ($comparison < 0) {
                $low = ftell($handle);
            } else {
                $high = $middle;
            }
        }

        return false;
    }
}
