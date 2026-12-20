<?php

declare(strict_types=1);

namespace App\Shared\Traits;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Adds a public ULID-based UUID column to a model, auto-generated on creation.
 */
trait HasUuid
{
    public static function bootHasUuid(): void
    {
        static::creating(function (Model $model): void {
            if ($model->getAttribute('uuid') === null) {
                $model->setAttribute('uuid', (string) Str::orderedUuid());
            }
        });
    }

    /**
     * Resolve route-model-binding by uuid first, then primary key.
     *
     * ⚠️ THE KEY IS ASKED ONLY FOR A VALUE THAT IS ALL DIGITS. MySQL compares a
     * string with an integer column by the string's LEADING digits, so
     * `id = '41c0…'` is `id = 41` and a uuid opened another record's row — the
     * lower id wins `first()`. SQLite compares them whole and never shows it.
     * And the value stays a string: an integer bound against `uuid` is the same
     * coercion from the other side.
     */
    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        $field ??= $this->getRouteKeyName();

        if ($field === 'uuid' || $field === 'id') {
            $value = (string) $value;

            return $query->where(function ($q) use ($value) {
                $q->where('uuid', $value);

                if (ctype_digit($value)) {
                    $q->orWhere('id', $value);
                }
            });
        }

        return parent::resolveRouteBindingQuery($query, $value, $field);
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
