<?php

namespace NarimanGardi\DisposableGuard\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static bool isDisposable(?string $email, ?bool $checkMx = null)
 * @method static bool isNotDisposable(?string $email, ?bool $checkMx = null)
 * @method static bool isDisposableDomain(?string $domain, ?bool $checkMx = null)
 * @method static string normalize(string $domain)
 * @method static \NarimanGardi\DisposableGuard\CustomDomains custom()
 *
 * @see \NarimanGardi\DisposableGuard\DisposableGuard
 */
class DisposableGuard extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \NarimanGardi\DisposableGuard\DisposableGuard::class;
    }
}
