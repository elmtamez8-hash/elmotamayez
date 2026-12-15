<?php

declare(strict_types=1);

namespace App\Modules\Schools\Support;

use App\Models\User;
use App\Modules\Schools\Enums\SuggestionStatus;
use App\Modules\Schools\Models\SchoolSuggestion;
use App\Modules\Tenancy\Support\Permissions;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The review queue's groups, and the three steps every decision on one shares
 * (spec 041 · FR-009…FR-013, research A7).
 *
 * A group is `(normalized_name, stage_slug, country)` over PENDING rows: three
 * students who typed «مدرسة الوكرة», «مدرسه الوكره» and «الوكرة» for the same
 * stage are one decision, taken once.
 *
 * ⚠️ THE DECISION RECEIVES THE GROUP'S IDS, NEVER ITS KEY, AND REFUSES ON THE
 * CLAIM'S AFFECTED COUNT. A status read before the UPDATE is a check two
 * reviewers both pass; the conditional UPDATE is the one statement only one of
 * them can win, so it is the guard and nothing before it is.
 */
final class SuggestionGroups
{
    /**
     * One row per pending group.
     *
     * ⚠️ EVERY SELECTED COLUMN IS GROUPED OR AGGREGATED, BECAUSE MySQL RUNS
     * `ONLY_FULL_GROUP_BY` AND SQLite DOES NOT. A bare `name` or `id` here is
     * green on the whole suite and a 500 on production — the four-SQL-forms
     * entry in `docs/gotchas/database.md`. `MIN(id)` is the row's key (Filament
     * needs one), `MIN(name)` one student's spelling to show. And the screen
     * sorts by an ALIAS with `defaultKeySort(false)`, because Filament would
     * otherwise append `ORDER BY school_suggestions.id`, which is the same
     * violation one clause later.
     *
     * @return Builder<SchoolSuggestion>
     */
    public static function query(): Builder
    {
        return SchoolSuggestion::query()
            ->selectRaw(
                'MIN(id) as id, normalized_name, stage_slug, country, MIN(name) as name, '
                .'COUNT(*) as students_count, MIN(created_at) as oldest_at'
            )
            ->where('status', SuggestionStatus::Pending->value)
            ->groupBy('normalized_name', 'stage_slug', 'country');
    }

    /** How many decisions wait — groups, the same unit as the screen's rows. */
    public static function pendingGroupCount(): int
    {
        return DB::query()->fromSub(self::query()->toBase(), 'suggestion_groups')->count();
    }

    /**
     * The pending ids of one group, read when the reviewer presses a button.
     *
     * ⚠️ BY THE KEY, NEVER FROM THE ROW FILAMENT HANDS THE ACTION. Filament
     * resolves an acted-on row with `->find($key)`, which puts `WHERE id = ?`
     * BEFORE the `GROUP BY` — the record it hands over is a group of one.
     *
     * @return list<int>
     */
    public static function pendingIdsOf(SchoolSuggestion $row): array
    {
        return array_values(SchoolSuggestion::query()
            ->where('status', SuggestionStatus::Pending->value)
            ->where('normalized_name', $row->normalized_name)
            ->where('stage_slug', $row->stage_slug)
            ->where('country', $row->country)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all());
    }

    /**
     * The Action's own permission check (A3): the panel's `->authorize()` is
     * one door, and the Action is the one every door shares.
     */
    public static function authorize(User $reviewer): void
    {
        if (! $reviewer->can(Permissions::SCHOOLS_MANAGE)) {
            throw new AuthorizationException('مراجعة المدارس المقترحة لفريق المنصّة.');
        }
    }

    /**
     * The ids, de-duplicated, and the one group they belong to.
     *
     * Reads every row named whatever its status: a decided group is refused by
     * the CLAIM, not here, so the claim stays the thing a test of «deciding
     * twice» exercises.
     *
     * @param  list<int>  $ids
     * @return array{ids: list<int>, stage_slug: string, country: string}
     */
    public static function groupOf(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));

        $keys = SchoolSuggestion::query()
            ->whereIn('id', $ids)
            ->get(['normalized_name', 'stage_slug', 'country'])
            ->map(fn (SchoolSuggestion $row): string => $row->normalized_name."\0".$row->stage_slug."\0".$row->country)
            ->unique()
            ->values();

        if ($ids === [] || $keys->count() !== 1) {
            throw new DomainException(self::changed());
        }

        [, $stageSlug, $country] = explode("\0", (string) $keys->first());

        return ['ids' => $ids, 'stage_slug' => $stageSlug, 'country' => $country];
    }

    /**
     * Link every student of the group who still holds a PENDING suggestion in
     * it to the school, and say who that was.
     *
     * ⚠️ NO `school_id IS NULL` CONDITION. `SuggestSchool` cleared the student's
     * school when they said theirs was not listed, and a student who since
     * picked a listed school lost their pending row with that pick (US3-6) — so
     * «pending in this group» is the whole predicate, and a condition on the old
     * school would skip a student it should link.
     *
     * ⚠️ THE WRITE IS INTO IDENTITY'S TABLE — the documented exception (A8): one
     * UPDATE of one column this feature added, inside the transaction that
     * decides it.
     *
     * Must run BEFORE {@see claim()}, which clears `pending_student_user_id`.
     *
     * @param  list<int>  $ids
     * @return list<int> the student user ids linked
     */
    public static function link(array $ids, int $schoolId): array
    {
        $pendingStudents = DB::table('school_suggestions')
            ->whereIn('id', $ids)
            ->whereNotNull('pending_student_user_id')
            ->select('student_user_id');

        $linked = array_values(DB::table('student_profiles')
            ->whereIn('user_id', $pendingStudents)
            ->orderBy('user_id')
            ->pluck('user_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all());

        if ($linked !== []) {
            DB::table('student_profiles')
                ->whereIn('user_id', $linked)
                ->update(['school_id' => $schoolId, 'updated_at' => now()]);
        }

        return $linked;
    }

    /**
     * Close the group: one conditional UPDATE on `status = pending`.
     *
     * ⚠️ THE AFFECTED COUNT IS THE REFUSAL. A second reviewer — or the same one
     * pressing twice — updates zero rows, and a group that lost a row since the
     * screen read it updates fewer than it names; either way the whole
     * transaction rolls back, the link with it.
     *
     * @param  list<int>  $ids
     * @return list<int> the student user ids whose pending rows were claimed
     */
    public static function claim(
        array $ids,
        SuggestionStatus $outcome,
        User $reviewer,
        ?int $schoolId = null,
        ?string $reason = null,
    ): array {
        $students = array_values(SchoolSuggestion::query()
            ->whereIn('id', $ids)
            ->where('status', SuggestionStatus::Pending->value)
            ->orderBy('student_user_id')
            ->pluck('student_user_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all());

        $affected = SchoolSuggestion::query()
            ->whereIn('id', $ids)
            ->where('status', SuggestionStatus::Pending->value)
            ->update([
                'status' => $outcome->value,
                'pending_student_user_id' => null,
                'school_id' => $schoolId,
                'reason' => $reason,
                'decided_by_user_id' => (int) $reviewer->getKey(),
                'decided_at' => now(),
            ]);

        if ($affected !== count($ids)) {
            throw new DomainException(self::changed());
        }

        return $students;
    }

    public static function changed(): string
    {
        return 'تغيّر هذا الاقتراح منذ فتحت الصفحة: قد يكون قُرِّر فيه أو تغيّر طلّابه. حدّث الصفحة وأعد المحاولة.';
    }
}
