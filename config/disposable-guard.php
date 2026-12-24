<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Source
    |--------------------------------------------------------------------------
    |
    | URL of a plain-text list with one domain per line. The default is the
    | auto-generated list of github.com/disposable/disposable-email-domains.
    | Swap "domains.txt" for "domains_forwarding.txt" to also block alias
    | services, or "domains_strict.txt" for the widest list.
    |
    */

    'source' => env(
        'DISPOSABLE_GUARD_SOURCE',
        'https://disposable.github.io/disposable-email-domains/domains.txt'
    ),

    /*
    |--------------------------------------------------------------------------
    | Minimum list size
    |--------------------------------------------------------------------------
    |
    | A downloaded list with fewer valid domains than this is rejected and the
    | previous list is kept. Protects against a broken or truncated download.
    |
    */

    'min_domains' => 10000,

    /*
    |--------------------------------------------------------------------------
    | Maximum shrink
    |--------------------------------------------------------------------------
    |
    | A downloaded list that is more than this percentage smaller than the
    | current one is rejected as well, since the real list only changes a
    | little from day to day. "disposable-guard:update --force" bypasses it.
    |
    */

    'max_shrink_percent' => 50,

    /*
    |--------------------------------------------------------------------------
    | Store
    |--------------------------------------------------------------------------
    |
    | Where the downloaded list is kept.
    |
    | "file"     - a sorted file on the local disk. No setup, but every server
    |              keeps its own copy, so use it for single-server apps.
    | "database" - a table shared by all servers. Use it when the app runs on
    |              more than one server. Requires running the migration.
    |
    */

    'store' => env('DISPOSABLE_GUARD_STORE', 'file'),

    'stores' => [

        'file' => [
            'path' => storage_path('framework/disposable-guard/domains.txt'),
        ],

        'database' => [
            // null uses the application's default connection.
            'connection' => env('DISPOSABLE_GUARD_DB_CONNECTION'),
            'table' => 'disposable_domains',
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Result cache
    |--------------------------------------------------------------------------
    |
    | How long, in seconds, the answer for a single domain is cached. Saves a
    | lookup when the same domain is checked repeatedly. 0 disables it.
    | "store" is a cache store name; null uses the default cache store.
    |
    */

    'cache' => [
        'ttl' => 3600,
        'store' => null,
        'prefix' => 'disposable-guard:',
    ],

    /*
    |--------------------------------------------------------------------------
    | Allowlist and blocklist
    |--------------------------------------------------------------------------
    |
    | "allow": domains that are never treated as disposable, even when they
    | appear in the downloaded list (e.g. gmail.com).
    | "block": extra domains that are always treated as disposable.
    |
    | Write domains without the @ sign.
    |
    */

    'allow' => [],

    'block' => [],

    /*
    |--------------------------------------------------------------------------
    | Custom domains (managed from your admin panel)
    |--------------------------------------------------------------------------
    |
    | Lets the application block or allow domains at runtime, without a code
    | change: DisposableGuard::custom()->block('example.com'). The entries
    | live in their own table, separate from the downloaded list, and work
    | with every store. They can be created and deleted, never edited.
    |
    | To use it, publish and run the migration, then enable it:
    |   php artisan vendor:publish --tag=disposable-guard-custom-migrations
    |
    */

    'custom' => [
        'enabled' => env('DISPOSABLE_GUARD_CUSTOM', false),
        // null uses the application's default connection.
        'connection' => env('DISPOSABLE_GUARD_CUSTOM_DB_CONNECTION'),
        'table' => 'disposable_custom_domains',
    ],

    /*
    |--------------------------------------------------------------------------
    | Subdomains
    |--------------------------------------------------------------------------
    |
    | When enabled, "user@anything.mailinator.com" is blocked because
    | "mailinator.com" is listed.
    |
    */

    'include_subdomains' => true,

    /*
    |--------------------------------------------------------------------------
    | Mail server (MX) check
    |--------------------------------------------------------------------------
    |
    | Throwaway services register new domains all the time but keep the same
    | mail servers. With this check, a domain that is not on the list is still
    | treated as disposable when one of its mail servers (MX records) is, or
    | is under, one of "servers", e.g. ['mail.tm', 'smtp.is'].
    |
    | "match_list" also compares the mail servers with the downloaded list.
    | It is off by default because the list contains domains of regular mail
    | hosts (yandex.net and improvmx.com, at the time of writing), so turning
    | it on flags every address hosted there. If you enable it, add those
    | hosts to "allow".
    |
    | "enabled" turns it on for every check. Leave it off to opt in per call:
    | the "not_disposable:mx" rule, (new NotDisposable)->mx(), or
    | DisposableGuard::isDisposable($email, true).
    |
    | The check does a DNS lookup the first time a domain is seen; the answer
    | is cached for "cache_ttl" seconds. Mail servers under an "allow" domain
    | are ignored.
    |
    */

    'mx' => [
        'enabled' => false,
        'servers' => [],
        'match_list' => false,
        'cache_ttl' => 86400,
    ],

    /*
    |--------------------------------------------------------------------------
    | Scheduled update
    |--------------------------------------------------------------------------
    |
    | When enabled, the package schedules "disposable-guard:update" itself,
    | daily at "time". With the "database" store it runs on one server only.
    | Disable it to schedule the command yourself.
    |
    */

    'schedule' => [
        'enabled' => true,
        'time' => '03:17',
    ],

];
