<?php

declare(strict_types=1);

namespace App\Shared\Support;

use Illuminate\Validation\ValidationException;

/**
 * Refuses an oversized list BEFORE the validator is built.
 *
 * `max` on the list is not enough where the rules carry a wildcard: Laravel
 * expands `rows.*.ids.*` over everything that was sent first, and that expansion
 * is the cost. Call it from `prepareForValidation()`.
 */
final class InputSize
{
    public static function refuseOver(string $field, mixed $rows, int $maxRows, ?string $nested = null, int $maxNested = 0): void
    {
        if (! is_array($rows)) {
            return;
        }

        $tooMany = count($rows) > $maxRows;

        foreach ($tooMany || $nested === null ? [] : $rows as $row) {
            $list = is_array($row) ? ($row[$nested] ?? null) : null;

            if (is_array($list) && count($list, COUNT_RECURSIVE) > $maxNested) {
                $tooMany = true;

                break;
            }
        }

        if ($tooMany) {
            throw ValidationException::withMessages([$field => 'العدد المُرسَل أكبر من المسموح.']);
        }
    }
}
