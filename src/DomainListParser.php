<?php

namespace NarimanGardi\DisposableGuard;

class DomainListParser
{
    /**
     * Turn a plain-text list (one domain per line) into normalized domains.
     *
     * Blank lines and "#" comments are ignored. Lines that are not a valid
     * domain name are dropped and counted.
     *
     * @return array{domains: array<int, string>, skipped: int}
     */
    public static function parse(string $contents): array
    {
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }

        $domains = [];
        $skipped = 0;

        foreach (preg_split('/\R/', $contents) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || $line[0] === '#') {
                continue;
            }

            $domain = DisposableGuard::normalize($line);

            if (static::isValidDomain($domain)) {
                $domains[$domain] = true;
            } else {
                $skipped++;
            }
        }

        return [
            'domains' => array_map('strval', array_keys($domains)),
            'skipped' => $skipped,
        ];
    }

    /**
     * A normalized host name with at least two labels.
     */
    public static function isValidDomain(string $domain): bool
    {
        return strlen($domain) <= 253
            && preg_match('/^(?:[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $domain) === 1;
    }
}
