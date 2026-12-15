<?php

declare(strict_types=1);

namespace App\Modules\Schools\Actions;

use App\Models\User;
use App\Modules\Schools\Enums\SuggestionStatus;
use App\Modules\Schools\Events\SchoolSuggestionsDecided;
use App\Modules\Schools\Models\School;
use App\Modules\Schools\Support\SuggestionGroups;
use App\Shared\Actions\Action;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * «دمج» — the typed-in name was a listed school spelt another way, so the group
 * is linked to that school and no school is created (spec 041 · US3-3).
 *
 * ⚠️ THE TARGET IS READ HERE, INSIDE THE TRANSACTION, THROUGH THE SIGNUP
 * PREDICATE (`School::offeredFor()`), NEVER TRUSTED FROM THE FORM. A school of
 * another country, a hidden one, or one that does not serve the group's stage
 * is a school the student could not have picked themselves — the same rule the
 * signup door asks, so the merge cannot link a student where the list would
 * not. The screen's options are built from the same predicate.
 */
class MergeSchoolSuggestion extends Action
{
    /** @param  list<int>  $suggestionIds  the group, as {@see SuggestionGroups::pendingIdsOf()} read it */
    public function handle(User $reviewer, array $suggestionIds, string $schoolUuid): School
    {
        SuggestionGroups::authorize($reviewer);

        $result = DB::transaction(function () use ($reviewer, $suggestionIds, $schoolUuid): array {
            $group = SuggestionGroups::groupOf($suggestionIds);

            $school = School::query()
                ->where('uuid', $schoolUuid)
                ->offeredFor($group['country'], $group['stage_slug'])
                ->first();

            if ($school === null) {
                throw new DomainException('اختر مدرسة ظاهرة من القائمة، في دولة الطلاب نفسها، وتقدّم مرحلتهم.');
            }

            $linked = SuggestionGroups::link($group['ids'], (int) $school->getKey());
            SuggestionGroups::claim($group['ids'], SuggestionStatus::Merged, $reviewer, (int) $school->getKey());

            return [$school, $linked];
        });

        /** @var School $school */
        [$school, $linked] = $result;

        SchoolSuggestionsDecided::dispatch(SuggestionStatus::Merged, $linked, $school->name);

        return $school;
    }
}
