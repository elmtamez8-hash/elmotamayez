<?php

declare(strict_types=1);

namespace App\Modules\Schools\Events;

use App\Modules\Schools\Enums\SuggestionStatus;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A group of typed-in schools was decided in `/admin` (spec 041 · FR-013).
 *
 * ⚠️ IT CARRIES THE STUDENTS THE DECISION ACTUALLY REACHED, NEVER THE GROUP AS
 * THE SCREEN SHOWED IT (research A7). An approval or a merge names the students
 * the link UPDATE wrote; a rejection names the students whose pending rows the
 * claim took. A student who had already picked a listed school is in neither,
 * so they are told nothing about a school that is no longer theirs.
 *
 * Fired AFTER the transaction returns: the listener tells a student they are at
 * a school, and that sentence must not exist for a link that rolled back.
 */
final class SchoolSuggestionsDecided
{
    use Dispatchable;

    /**
     * @param  list<int>  $studentUserIds
     * @param  string|null  $schoolName  the school linked — null for a rejection
     */
    public function __construct(
        public readonly SuggestionStatus $outcome,
        public readonly array $studentUserIds,
        public readonly ?string $schoolName,
    ) {}
}
