<?php

namespace NarimanGardi\DisposableGuard\Models;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;
use NarimanGardi\DisposableGuard\CustomDomains;
use NarimanGardi\DisposableGuard\DisposableGuard;
use NarimanGardi\DisposableGuard\DomainListParser;
use NarimanGardi\DisposableGuard\Exceptions\InvalidDomain;

/**
 * A domain that the application blocked or allowed by hand, on top of the
 * downloaded list. Entries can be created and deleted, never edited.
 *
 * @property int $id
 * @property string $domain
 * @property string $type "block" or "allow"
 * @property string|null $note
 * @property string|null $added_by_type
 * @property int|string|null $added_by_id
 * @property-read Model|null $addedBy
 * @property-read string|null $added_by_name
 */
class CustomDomain extends Model
{
    public const BLOCK = 'block';

    public const ALLOW = 'allow';

    /** Attributes tried, in order, when no name resolver is registered. */
    protected const NAME_ATTRIBUTES = ['name', 'full_name', 'username', 'email'];

    protected static ?Closure $addedByNameResolver = null;

    protected $guarded = [];

    /**
     * Tell the package how to turn whoever added an entry into a display
     * name, e.g. in a service provider:
     *
     *     CustomDomain::resolveAddedByNameUsing(fn ($model) => $model->full_name);
     *
     * Pass null to go back to the default.
     */
    public static function resolveAddedByNameUsing(?Closure $resolver): void
    {
        static::$addedByNameResolver = $resolver;
    }

    protected static function booted(): void
    {
        static::creating(function (CustomDomain $entry) {
            $entry->domain = static::normalizeDomain((string) $entry->domain);

            if (! in_array($entry->type, [static::BLOCK, static::ALLOW], true)) {
                throw new InvalidDomain('The type of a custom domain must be "block" or "allow".');
            }
        });

        static::updating(function () {
            throw new LogicException('Custom domains cannot be edited. Delete the entry and add a new one.');
        });

        static::created(fn () => app(CustomDomains::class)->flush());
        static::deleted(fn () => app(CustomDomains::class)->flush());
    }

    /**
     * Accepts a domain or an email address and returns the normalized domain.
     *
     * @throws InvalidDomain
     */
    public static function normalizeDomain(string $value): string
    {
        $position = strrpos($value, '@');
        $domain = DisposableGuard::normalize($position === false ? $value : substr($value, $position + 1));

        if (! DomainListParser::isValidDomain($domain)) {
            throw new InvalidDomain("[{$value}] is not a valid domain name.");
        }

        return $domain;
    }

    public function getConnectionName()
    {
        return config('disposable-guard.custom.connection');
    }

    public function getTable()
    {
        return config('disposable-guard.custom.table', 'disposable_custom_domains');
    }

    /**
     * The admin, user or other model that added the entry.
     */
    public function addedBy(): MorphTo
    {
        return $this->morphTo(__FUNCTION__, 'added_by_type', 'added_by_id');
    }

    /**
     * Display name of whoever added the entry, or null when unknown.
     */
    public function getAddedByNameAttribute(): ?string
    {
        $model = $this->addedBy;

        if (! $model instanceof Model) {
            return null;
        }

        if (static::$addedByNameResolver !== null) {
            $name = (static::$addedByNameResolver)($model, $this);

            return $name === null ? null : (string) $name;
        }

        foreach (static::NAME_ATTRIBUTES as $attribute) {
            $value = $model->getAttribute($attribute);

            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        return class_basename($model).' #'.$model->getKey();
    }
}
