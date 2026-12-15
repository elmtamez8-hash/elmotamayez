<?php

declare(strict_types=1);

namespace App\Modules\Schools\Support;

use App\Modules\Schools\Enums\SuggestionStatus;
use App\Modules\Schools\Models\School;
use App\Modules\Schools\Models\SchoolLinkReport;
use App\Modules\Schools\Models\SchoolSuggestion;
use App\Shared\Contracts\PersonalDataOwner;
use App\Shared\Data\DataSubject;
use App\Shared\Support\ErasureMode;
use App\Shared\Support\ExpiryBehaviour;
use App\Shared\Support\ExportWalk;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What the Schools module holds about a person (spec 041 · FR-019 · A9).
 *
 * Three categories, all `Delete` — each row is the person's own statement and
 * nothing counts it:
 *  - `school_suggestion` — a school a student typed (`school_suggestions`);
 *  - `broken_link_report` — «اللينك مش شغال» (`school_link_reports`);
 *  - `teacher_school` — the schools a teacher says they teach at (`school_teacher`).
 *
 * The student's CHOSEN school is not here: it is a column on `student_profiles`,
 * so it is Identity's `student_school`, erased with the rest of that profile.
 *
 * ⚠️ THE REVIEWER'S COLUMNS ARE A SECOND PERSON. `decided_by_user_id` and
 * `resolved_by_user_id` name the platform officer who decided — erasing THAT
 * officer clears them and keeps the decision, the `WhiteboardPersonalData`
 * editor-lock shape.
 *
 * ⚠️ `teacher_school` IS READ THROUGH A JOIN ON `teacher_profiles.user_id`, never
 * through the `TeacherProfile` model: that model carries `BelongsToWorkspace`
 * and soft deletes, and either one would hide the rows of a teacher who left —
 * exactly the person most likely to ask for erasure.
 */
class SchoolsPersonalData implements PersonalDataOwner
{
    public function moduleKey(): string
    {
        return 'schools';
    }

    /** @return list<string> */
    public function describe(): array
    {
        return ['school_suggestion', 'broken_link_report', 'teacher_school'];
    }

    /** @return iterable<string, array<int, array<string, mixed>>> */
    public function export(DataSubject $subject): iterable
    {
        $userId = (int) $subject->user->getKey();

        yield from ExportWalk::keyed(
            'school_suggestion',
            SchoolSuggestion::query()
                ->where('student_user_id', $userId)
                ->select(['id', 'uuid', 'name', 'country', 'stage_slug', 'status', 'reason', 'decided_at', 'created_at']),
            fn (SchoolSuggestion $suggestion): array => [
                'uuid' => $suggestion->uuid,
                'name' => $suggestion->name,
                'country' => $suggestion->country,
                'stage' => $suggestion->stage_slug,
                'status' => $suggestion->status->value,
                'reason' => $suggestion->reason,
                'decided_at' => ExportWalk::at($suggestion->decided_at),
                'created_at' => ExportWalk::at($suggestion->created_at),
            ],
            column: 'id',
        );

        yield from ExportWalk::keyed(
            'broken_link_report',
            SchoolLinkReport::query()
                ->leftJoin('school_links', 'school_links.id', '=', 'school_link_reports.school_link_id')
                ->where('school_link_reports.reporter_user_id', $userId)
                ->select([
                    'school_link_reports.id',
                    'school_link_reports.created_at',
                    'school_link_reports.resolved_at',
                    'school_links.title as link_title',
                    'school_links.original_url as link_url',
                ]),
            fn (SchoolLinkReport $report): array => [
                'link_title' => $report->getAttribute('link_title'),
                'link_url' => $report->getAttribute('link_url'),
                'created_at' => ExportWalk::at($report->created_at),
                'resolved_at' => ExportWalk::at($report->resolved_at),
            ],
            column: 'school_link_reports.id',
        );

        yield from ExportWalk::keyed(
            'teacher_school',
            School::query()
                ->join('school_teacher', 'school_teacher.school_id', '=', 'schools.id')
                ->join('teacher_profiles', 'teacher_profiles.id', '=', 'school_teacher.teacher_profile_id')
                ->where('teacher_profiles.user_id', $userId)
                ->select(['schools.id', 'schools.name', 'schools.country']),
            fn (School $school): array => [
                'school' => $school->name,
                'country' => $school->country,
            ],
            column: 'schools.id',
        );
    }

    /** ⚠️ THE MODE IS RECEIVED, NEVER INVENTED — and this module's is `Delete`. */
    public function erase(DataSubject $subject, ErasureMode $mode, int $limit): int
    {
        if ($mode === ErasureMode::Retain) {
            return 0;
        }

        $userId = (int) $subject->user->getKey();

        // The officer's name on a decision goes; the decision stays.
        DB::table('school_suggestions')->where('decided_by_user_id', $userId)->update(['decided_by_user_id' => null]);
        DB::table('school_link_reports')->where('resolved_by_user_id', $userId)->update(['resolved_by_user_id' => null]);

        if ($mode !== ErasureMode::Delete) {
            return 0;
        }

        $processed = SchoolSuggestion::query()
            ->where('student_user_id', $userId)
            ->limit($limit)
            ->delete();

        if ($processed < $limit) {
            $processed += SchoolLinkReport::query()
                ->where('reporter_user_id', $userId)
                ->limit($limit - $processed)
                ->delete();
        }

        if ($processed < $limit) {
            $processed += DB::table('school_teacher')
                ->whereIn('teacher_profile_id', DB::table('teacher_profiles')->where('user_id', $userId)->select('id'))
                ->limit($limit - $processed)
                ->delete();
        }

        return $processed;
    }

    /**
     * Decided suggestions and resolved reports age out; a PENDING suggestion and
     * an OPEN report never do — the first is a student still waiting for an
     * answer, the second a link still broken. `teacher_school` has no clock: it
     * is held for as long as the teacher keeps it.
     *
     * The age is measured from the DECISION (`decided_at` / `resolved_at`), not
     * from the row's birth: a suggestion that waited a year for review is not
     * already a year past its retention on the day it is decided.
     *
     * @param  list<int>  $exemptUserIds  subjects under a live hold — their rows stay.
     */
    public function expire(
        string $category,
        CarbonImmutable $before,
        ExpiryBehaviour $mode,
        int $limit,
        array $exemptUserIds = [],
    ): int {
        if ($mode !== ExpiryBehaviour::Delete) {
            return 0;
        }

        // Both owner columns are NOT NULL, so a bare `whereNotIn` is correct —
        // the `orWhereNull` trap (`compliance.md`) bites on nullable ones only.
        return match ($category) {
            'school_suggestion' => SchoolSuggestion::query()
                ->where('status', '!=', SuggestionStatus::Pending->value)
                ->whereNotNull('decided_at')
                ->where('decided_at', '<', $before->toDateTimeString())
                ->when($exemptUserIds !== [], fn ($query) => $query->whereNotIn('student_user_id', $exemptUserIds))
                ->limit($limit)
                ->delete(),
            'broken_link_report' => SchoolLinkReport::query()
                ->whereNull('open_key')
                ->whereNotNull('resolved_at')
                ->where('resolved_at', '<', $before->toDateTimeString())
                ->when($exemptUserIds !== [], fn ($query) => $query->whereNotIn('reporter_user_id', $exemptUserIds))
                ->limit($limit)
                ->delete(),
            default => 0,
        };
    }
}
