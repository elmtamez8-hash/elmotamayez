<?php

declare(strict_types=1);

namespace App\Modules\Schools\Enums;

/**
 * Where a student's typed-in school stands (spec 041 · FR-009…FR-012).
 *
 * `pending` moves to exactly one of the other three and never back: a decision
 * is final. A string column with this backed enum, never `->enum()` (A8).
 */
enum SuggestionStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Merged = 'merged';
    case Rejected = 'rejected';

    public function isDecided(): bool
    {
        return $this !== self::Pending;
    }
}
