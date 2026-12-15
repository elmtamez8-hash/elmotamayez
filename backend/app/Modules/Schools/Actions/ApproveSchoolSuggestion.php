<?php

declare(strict_types=1);

namespace App\Modules\Schools\Actions;

use App\Models\User;
use App\Modules\Marketplace\Models\GradeLevel;
use App\Modules\Marketplace\Support\MarketplaceCache;
use App\Modules\Schools\Enums\SuggestionStatus;
use App\Modules\Schools\Events\SchoolSuggestionsDecided;
use App\Modules\Schools\Models\School;
use App\Modules\Schools\Support\SchoolNameNormalizer;
use App\Modules\Schools\Support\SuggestionGroups;
use App\Shared\Actions\Action;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * «موافقة» — the typed-in school becomes a listed one, and every student of the
 * group is linked to it (spec 041 · FR-010, FR-011, research A7).
 *
 * In ONE transaction: the school and its stages, the link, the claim. The claim
 * is last because the link reads the `pending_student_user_id` it clears, and
 * its affected count is the refusal — a second approval of the same group
 * rolls back with the school it had just created.
 *
 * ⚠️ TWO REFUSALS BEFORE ANY WRITE:
 *  - the stages must include the group's own stage: a preparatory student
 *    linked to a school offered to primary students only has a school the
 *    signup list would never show them, and an empty shelf;
 *  - a school of the same NORMALISED name in the country is a duplicate in
 *    waiting — «الوكرة» and «مدرسة الوكرة» would be two rows students pick
 *    between at random. The answer is «دمج», and the message says so. Hidden
 *    schools count: hiding one does not free its name.
 */
class ApproveSchoolSuggestion extends Action
{
    /**
     * @param  list<int>  $suggestionIds  the group, as {@see SuggestionGroups::pendingIdsOf()} read it
     * @param  list<string>  $stageSlugs
     */
    public function handle(User $reviewer, array $suggestionIds, string $name, array $stageSlugs): School
    {
        SuggestionGroups::authorize($reviewer);

        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        if ($name === '' || mb_strlen($name) > 120) {
            throw new DomainException('اكتب اسم المدرسة (120 حرفاً على الأكثر).');
        }

        $result = DB::transaction(function () use ($reviewer, $suggestionIds, $name, $stageSlugs): array {
            $group = SuggestionGroups::groupOf($suggestionIds);

            $stageIds = $this->stageIds($stageSlugs, $group['stage_slug']);
            $this->refuseDuplicate($name, $group['country'], $group['stage_slug']);

            $school = School::query()->create([
                'name' => $name,
                'slug' => null,
                'country' => $group['country'],
                'is_active' => true,
                'sort_order' => 0,
            ]);
            // Through the relation, so `SchoolStage` fires its own flush.
            $school->stages()->attach($stageIds);

            $linked = SuggestionGroups::link($group['ids'], (int) $school->getKey());
            SuggestionGroups::claim($group['ids'], SuggestionStatus::Approved, $reviewer, (int) $school->getKey());

            return [$school, $linked];
        });

        /** @var School $school */
        [$school, $linked] = $result;

        // After the commit (A8): `/signup/schools` must offer the new school on
        // the very next request.
        MarketplaceCache::flush();

        SchoolSuggestionsDecided::dispatch(SuggestionStatus::Approved, $linked, $school->name);

        return $school;
    }

    /**
     * Active stages by slug, refusing an unknown one and a list without the
     * group's own stage.
     *
     * @param  list<string>  $stageSlugs
     * @return list<int>
     */
    private function stageIds(array $stageSlugs, string $groupStage): array
    {
        $stageSlugs = array_values(array_unique($stageSlugs));

        if (! in_array($groupStage, $stageSlugs, true)) {
            throw new DomainException('مراحل المدرسة يجب أن تشمل مرحلة الطلاب الذين اقترحوها.');
        }

        $ids = array_values(GradeLevel::query()
            ->whereIn('slug', $stageSlugs)
            ->where('is_active', true)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all());

        if (count($ids) !== count($stageSlugs)) {
            throw new DomainException('إحدى المراحل المختارة غير متاحة.');
        }

        return $ids;
    }

    /**
     * ⚠️ IN PHP, BECAUSE `schools.name` IS A TRANSLATABLE JSON DOCUMENT WITH NO
     * NORMALISED COLUMN BESIDE IT. A country holds tens of schools, not
     * thousands, so reading its names is cheaper than a column kept in step.
     */
    private function refuseDuplicate(string $name, string $country, string $stageSlug): void
    {
        $key = SchoolNameNormalizer::normalize($name);

        $existing = School::query()
            ->where('country', $country)
            ->get(['id', 'name'])
            ->first(fn (School $school): bool => SchoolNameNormalizer::normalize($school->name) === $key);

        if ($existing === null) {
            return;
        }

        /*
        | ⚠️ «دمج» IS OFFERED ONLY WHERE IT WOULD BE ACCEPTED. The merge takes a
        | school the students could pick (`offeredFor()`), so a match that is
        | hidden or does not serve the group's stage is named as such — a
        | sentence pointing at a button that refuses is a dead end.
        */
        $mergeable = School::query()
            ->whereKey($existing->getKey())
            ->offeredFor($country, $stageSlug)
            ->exists();

        throw new DomainException($mergeable
            ? "توجد مدرسة بهذا الاسم في القائمة («{$existing->name}»). استخدم «دمج» لربط الطلاب بها."
            : "توجد مدرسة بهذا الاسم («{$existing->name}»)، لكنها مخفية أو لا تقدّم مرحلة هؤلاء الطلاب، فلا يمكن الدمج فيها الآن. أظهرها أو أضف المرحلة إليها أولاً، أو ارفض الاقتراح.");
    }
}
