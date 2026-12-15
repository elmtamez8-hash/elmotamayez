<?php

declare(strict_types=1);

namespace App\Modules\Schools\Actions;

use App\Models\User;
use App\Modules\Marketplace\Models\GradeLevel;
use App\Modules\Marketplace\Support\MarketplaceCache;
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
 * ⚠️ THE TARGET IS READ HERE, INSIDE THE TRANSACTION, NEVER TRUSTED FROM THE
 * FORM: a visible school in the students' own country. A school of another
 * country, or a hidden one, is refused.
 *
 * ⚠️ AND A TARGET THAT DOES NOT SERVE THE GROUP'S STAGE GAINS IT HERE (owner
 * decision 2026-12-15). One name is one school with several stages, so «الوكرة»
 * approved for preparatory and later suggested by secondary students is the
 * same school: without this, approve refuses the duplicate name and merge
 * refuses the stage, and the only button left is «رفض».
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
                ->where('is_active', true)
                ->where('country', strtoupper($group['country']))
                ->first();

            if ($school === null) {
                throw new DomainException('اختر مدرسة ظاهرة من القائمة، في دولة الطلاب نفسها.');
            }

            if (! $school->stages()->where('grade_levels.slug', $group['stage_slug'])->exists()) {
                $stageId = GradeLevel::query()->where('slug', $group['stage_slug'])->where('is_active', true)->value('id');

                if ($stageId === null) {
                    throw new DomainException('مرحلة الطلاب غير متاحة.');
                }

                // Through the relation, so `SchoolStage` fires its own flush.
                $school->stages()->attach((int) $stageId);
            }

            $linked = SuggestionGroups::link($group['ids'], (int) $school->getKey());
            SuggestionGroups::claim($group['ids'], SuggestionStatus::Merged, $reviewer, (int) $school->getKey());

            return [$school, $linked];
        });

        /** @var School $school */
        [$school, $linked] = $result;

        MarketplaceCache::flush();
        SchoolSuggestionsDecided::dispatch(SuggestionStatus::Merged, $linked, $school->name);

        return $school;
    }
}
