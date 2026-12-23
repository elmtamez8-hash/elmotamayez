<?php

declare(strict_types=1);

namespace App\Modules\Payments\Enums;

/**
 * Which lessons a balance row pays for (spec 044).
 *
 * `Any` holds what was sold before credits had a type. The other two carry the
 * values of `ClassSessionType`, so a session's own type names its row.
 */
enum CreditSessionType: string
{
    case Any = 'any';
    case Individual = 'individual';
    case Group = 'group';

    public function label(): string
    {
        return match ($this) {
            self::Any => 'لكل الحصص',
            self::Individual => 'فردية',
            self::Group => 'جماعية',
        };
    }
}
