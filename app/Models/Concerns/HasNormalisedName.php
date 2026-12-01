<?php

namespace App\Models\Concerns;

/**
 * Reference data imported from client workbooks, where one thing is spelled
 * several ways. `normalised` is the unique key and is written here, never by
 * hand, so casing and stray whitespace cannot create a second row.
 */
trait HasNormalisedName
{
    public static function bootHasNormalisedName(): void
    {
        static::saving(function ($model) {
            $model->name = static::cleanName($model->name);
            $model->normalised = static::normalise($model->name);
        });
    }

    public static function cleanName(?string $raw): string
    {
        $value = str_replace("\xc2\xa0", ' ', (string) $raw);

        return trim(preg_replace('/\s+/u', ' ', $value));
    }

    public static function normalise(?string $raw): string
    {
        return mb_strtolower(static::cleanName($raw));
    }

    /** The tenant's row for this name, created the first time it is seen. */
    public static function resolve(string $name, int $tenantId, array $attributes = []): static
    {
        return static::withoutGlobalScopes()->firstOrCreate(
            ['tenant_id' => $tenantId, 'normalised' => static::normalise($name)],
            ['name' => $name, ...$attributes],
        );
    }
}
