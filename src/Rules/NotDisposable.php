<?php

namespace NarimanGardi\DisposableGuard\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use NarimanGardi\DisposableGuard\DisposableGuard;

/**
 * Fails when the value is an email address of a disposable email service.
 *
 * It does not check that the value is a well-formed email address: combine it
 * with the "email" rule.
 */
class NotDisposable implements ValidationRule
{
    /** null follows the "mx.enabled" setting. */
    protected ?bool $checkMx = null;

    /**
     * Also inspect the domain's mail servers (or not), whatever the config says.
     */
    public function mx(bool $check = true): static
    {
        $this->checkMx = $check;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! static::passesFor($value, $this->checkMx)) {
            $fail(static::message());
        }
    }

    public static function passesFor(mixed $value, ?bool $checkMx = null): bool
    {
        if (! is_string($value)) {
            return true;
        }

        return app(DisposableGuard::class)->isNotDisposable($value, $checkMx);
    }

    /**
     * The error message in the current locale. A "not_disposable" line in the
     * application's own validation language file takes precedence over the
     * package translation.
     */
    public static function message(): string
    {
        $line = trans('validation.not_disposable');

        return is_string($line) && $line !== 'validation.not_disposable'
            ? $line
            : (string) trans('disposable-guard::validation.not_disposable');
    }
}
