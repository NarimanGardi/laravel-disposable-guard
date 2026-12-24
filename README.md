# Laravel Disposable Guard

[![tests](https://github.com/NarimanGardi/laravel-disposable-guard/actions/workflows/tests.yml/badge.svg)](https://github.com/NarimanGardi/laravel-disposable-guard/actions/workflows/tests.yml)

Blocks disposable ("temp mail") email addresses in Laravel, using a domain list
that the package downloads and keeps up to date by itself.

- **Always current.** The list is fetched from
  [disposable/disposable-email-domains](https://github.com/disposable/disposable-email-domains)
  (more than 110,000 domains, regenerated daily) on a schedule. Nothing is bundled, so nothing goes stale.
- **Never in the request path.** Downloads happen in a scheduled command. A check is a
  local lookup that takes a fraction of a millisecond.
- **Works on one server or many.** Keep the list in a local file, or in a database table
  shared by all servers.
- **Fails open.** If the list is missing, the database is down or DNS does not answer,
  addresses are let through and a warning is logged. Registration never breaks because of this package.

Supports PHP 8.1+ and Laravel 10, 11, 12 and 13.

## Installation

```bash
composer require narimangardi/laravel-disposable-guard
```

Download the list once (and add this to your deploy script, so a new server never starts without one):

```bash
php artisan disposable-guard:update
```

That is all a single-server application needs. The package schedules the daily update
itself, as long as the [Laravel scheduler](https://laravel.com/docs/scheduling#running-the-scheduler) is running.

### Applications on more than one server

Use the database store, so every server shares one list:

```bash
php artisan vendor:publish --tag=disposable-guard-migrations
php artisan migrate
```

```dotenv
DISPOSABLE_GUARD_STORE=database
```

```bash
php artisan disposable-guard:update
```

With the database store the scheduled update runs on one server only. This relies on
Laravel's `onOneServer()`, which needs a shared default cache store (redis, database,
memcached or dynamodb).

## Usage

### Validation

```php
use NarimanGardi\DisposableGuard\Rules\NotDisposable;

$request->validate([
    'email' => ['required', 'email', new NotDisposable],
]);

// or as a string rule
$request->validate([
    'email' => 'required|email|not_disposable',
]);
```

The rule only judges values that look like an email address. Combine it with `email`
(and `required`), which report malformed or missing input.

### Anywhere else

```php
use NarimanGardi\DisposableGuard\Facades\DisposableGuard;

DisposableGuard::isDisposable('someone@mailinator.com');   // true
DisposableGuard::isNotDisposable('someone@gmail.com');     // true
DisposableGuard::isDisposableDomain('mailinator.com');     // true
```

Matching ignores case, surrounding whitespace and a trailing dot, compares international
domains in punycode form, and by default also flags subdomains of listed domains
(`someone@inbox.mailinator.com`).

## Keeping the list up to date

```bash
php artisan disposable-guard:update          # download if the source changed
php artisan disposable-guard:update --force  # download regardless, and accept a much smaller list
```

The update is scheduled daily at 03:17 (server time) by the package. To change the time
or schedule it yourself:

```php
// config/disposable-guard.php
'schedule' => ['enabled' => false],

// Laravel 11+: routes/console.php
Schedule::command('disposable-guard:update')->twiceDaily();

// Laravel 10: app/Console/Kernel.php, inside schedule()
$schedule->command('disposable-guard:update')->twiceDaily();
```

A download only replaces the current list when it passes every check. Otherwise the
command fails, logs an error and keeps the previous list:

| Situation | Result |
|---|---|
| Source unchanged (HTTP 304) | Nothing is downloaded |
| Network error or HTTP error, after 3 attempts | Rejected |
| Fewer valid domains than `min_domains` (default 10,000), e.g. an error page | Rejected |
| More than `max_shrink_percent` (default 50%) smaller than the current list | Rejected, unless `--force` |

## Configuration

```bash
php artisan vendor:publish --tag=disposable-guard-config
```

| Key | Default | Purpose |
|---|---|---|
| `source` | `domains.txt` of disposable-email-domains | URL of a plain-text list, one domain per line. Env: `DISPOSABLE_GUARD_SOURCE` |
| `min_domains` | `10000` | Smallest download that is accepted |
| `max_shrink_percent` | `50` | Largest accepted shrink compared with the current list |
| `store` | `file` | `file` or `database`. Env: `DISPOSABLE_GUARD_STORE` |
| `stores.file.path` | `storage/framework/disposable-guard/domains.txt` | Where the file store keeps the list |
| `stores.database.connection` | `null` (default connection) | Env: `DISPOSABLE_GUARD_DB_CONNECTION` |
| `stores.database.table` | `disposable_domains` | Table of the database store |
| `cache.ttl` | `3600` | Seconds the answer for one domain is cached; `0` disables |
| `cache.store` | `null` (default store) | Cache store to use |
| `allow` | `[]` | Domains that are never disposable |
| `block` | `[]` | Extra domains that are always disposable |
| `include_subdomains` | `true` | Also flag subdomains of listed domains |
| `mx.*` | off | See [Mail server check](#mail-server-mx-check) |
| `schedule.enabled` / `schedule.time` | `true` / `03:17` | The built-in daily update |

### Other lists from the same source

The source project publishes wider lists. To also block alias and forwarding services
(SimpleLogin, Firefox Relay, Apple Hide My Email, ...):

```dotenv
DISPOSABLE_GUARD_SOURCE=https://disposable.github.io/disposable-email-domains/domains_forwarding.txt
```

### Allowlist and blocklist

```php
'allow' => ['partner-company.com'],   // wins over everything else
'block' => ['some-new-tempmail.io'],  // added on top of the downloaded list
```

Both apply immediately. Because results are cached per domain, a change in the
*downloaded* list can take up to `cache.ttl` seconds to show for a domain that was
checked recently.

## Mail server (MX) check

Throwaway services register new domains all the time, but they keep the same mail
servers. A brand-new domain is not on any list yet, while its MX records still point at
the service. This optional check catches those: name the mail servers you want to block,
and any domain whose mail is handled by them is treated as disposable.

```php
// config/disposable-guard.php
'mx' => [
    'enabled' => false,
    'servers' => ['mail.tm', 'smtp.is'],
    'match_list' => false,
    'cache_ttl' => 86400,
],
```

Opt in per call, or set `mx.enabled` to use it for every check:

```php
'email' => 'required|email|not_disposable:mx',
'email' => ['required', 'email', (new NotDisposable)->mx()],
DisposableGuard::isDisposable($email, true);
```

Things to know:

- It does a DNS lookup the first time a domain is seen. The answer is cached for
  `mx.cache_ttl` seconds (an empty or failed answer for five minutes). PHP's DNS lookup
  has no timeout setting, so a slow resolver can delay that first check.
- Domains that are already listed, and domains on your `allow` list, are never looked up.
- `match_list` additionally compares the mail servers with the downloaded list. It is
  off by default: the list contains domains of regular mail hosts (`yandex.net` and
  `improvmx.com` at the time of writing), so enabling it flags every domain hosted
  there. If you turn it on, add such hosts to `allow`.

## Translations

The error message ships in English, Arabic (`ar`), Central Kurdish (`ckb`) and French;
other locales fall back to English. Your application can override or add languages
without touching the package, in any of these ways:

```bash
php artisan vendor:publish --tag=disposable-guard-lang
```

```php
// lang/vendor/disposable-guard/de/validation.php  - override or add a language
return ['not_disposable' => 'Wegwerf-Adressen sind nicht erlaubt.'];

// lang/de/validation.php  - or use your application's own validation file
'not_disposable' => 'Wegwerf-Adressen sind nicht erlaubt.',

// or a message for one validator (string rule only)
Validator::make($data, $rules, ['email.not_disposable' => '...']);
```

## What this package does not do

It checks the domain. It cannot tell that `name+1@gmail.com`, `name+2@gmail.com` and
`n.a.m.e@gmail.com` are the same Gmail inbox. If people abuse sign-up bonuses that way,
normalize addresses before your uniqueness check as well.

## Testing

```bash
composer test
```

The suite uses in-memory SQLite. To run it against a real server:

```bash
DB_CONNECTION=mysql DB_DATABASE=disposable_guard_test DB_USERNAME=root DB_PASSWORD= composer test
DB_CONNECTION=pgsql DB_DATABASE=disposable_guard_test DB_USERNAME=postgres DB_PASSWORD= composer test
```

## Credits

The domain list is maintained by the
[disposable](https://github.com/disposable/disposable) project. If a legitimate domain
is listed, add it to `allow` and report it there.

## License

MIT. See [LICENSE](LICENSE).
