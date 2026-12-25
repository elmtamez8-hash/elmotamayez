<?php

declare(strict_types=1);

namespace App\Modules\Community\Jobs;

use App\Models\User;
use App\Modules\Community\Models\AssistantAssignment;
use App\Modules\Community\Models\GradingScheme;
use App\Modules\Community\Models\PeriodicReview;
use App\Modules\Community\Models\ReportCard;
use App\Modules\Community\Models\ReportCardSegment;
use App\Modules\Community\Support\GradeWeighting;
use App\Modules\Courses\Models\Course;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Support\TeachingMembers;
use App\Shared\Contracts\SessionAttendanceDirectory;
use App\Shared\Contracts\StudentGradeDirectory;
use App\Shared\Support\TeacherSlice;
use App\Shared\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Build the cumulative report cards of ONE chunk of students (FR-036, FR-041).
 *
 * Dispatched by {@see BuildReportCardsJob}, which enumerates the period's
 * (student, workspace) pairs and hands out {@see BuildReportCardsJob::STUDENTS_PER_JOB}
 * students per job. Every workspace of a student arrives in the SAME chunk — see
 * the parent for why a student is never split.
 *
 * ⚠️ SAFE TO RUN TWICE, AND THAT IS WHAT MAKES A FAILED CHUNK RECOVERABLE. The
 * card is claimed by its unique key (`claimCard()`), a published card is skipped,
 * and the publish is a conditional UPDATE only one run can win — so re-dispatching
 * the whole period re-does exactly the cards that are not finished.
 *
 * ⚠️ AND `WorkspaceContext::set()` IS FORBIDDEN HERE (NFR-012). It is an
 * application-wide singleton that caches its resolution, so a set inside a queued
 * job leaks that workspace into whatever the same worker handles next.
 * `forWorkspace()` restores the previous context and spatie's team id afterwards.
 */
class BuildStudentReportCardsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * @param  array<int, list<int>>  $workspaceIdsByStudent  student id => the workspaces they studied in
     */
    public function __construct(
        private readonly string $periodStart,
        private readonly string $periodEnd,
        public readonly array $workspaceIdsByStudent,
    ) {
        $this->onQueue('report-cards');
    }

    public function handle(
        StudentGradeDirectory $grades,
        SessionAttendanceDirectory $attendance,
        GradeWeighting $weighting,
        WorkspaceContext $context,
    ): void {
        $from = CarbonImmutable::parse($this->periodStart);
        $to = CarbonImmutable::parse($this->periodEnd);

        foreach ($this->workspaceIdsByStudent as $studentId => $workspaceIds) {
            $student = User::query()->find($studentId);

            if ($student === null) {
                continue;
            }

            $card = $this->claimCard($studentId, $from, $to);

            // A published card is a document somebody has already read. Nothing
            // rebuilds it — that is FR-052 with the weights left out of it.
            if ($card->published_at !== null) {
                continue;
            }

            $improvements = [];

            foreach (array_unique($workspaceIds) as $workspaceId) {
                $workspace = Workspace::query()->find($workspaceId);

                if ($workspace === null) {
                    continue;
                }

                $context->forWorkspace($workspace, function () use (
                    $card, $student, $workspace, $from, $to, $grades, $attendance, $weighting, &$improvements
                ): void {
                    foreach ($this->slicesOf($student, $workspace) as $slice) {
                        $improvement = $this->buildSegment(
                            $card, $student, $workspace, $from, $to, $grades, $attendance, $weighting, $slice
                        );

                        if ($improvement !== null) {
                            $improvements[] = $improvement;
                        }
                    }
                });
            }

            $this->publish($card, $improvements);
        }
    }

    /**
     * ⚠️ `insertOrIgnore` WITH `uuid` AND `created_at` PASSED EXPLICITLY, THEN A
     * READ-BACK THAT THROWS ON ZERO. The pattern `CreditLedger::writeEntry()`
     * established: `insertOrIgnore` writes without booting the model, so
     * `HasUuid` never fires — and on MySQL the resulting NOT NULL violation is
     * downgraded to a warning and `''` is stored, after which every later card
     * collides on `unique(uuid)`, is read as "already recorded", and is silently
     * skipped while every caller reports success.
     *
     * The read-back is the other half: zero rows means EITHER a duplicate (two
     * runs of the same period, which is fine) OR a swallowed failure, so the row
     * is fetched by its key and a miss throws rather than returning null.
     */
    private function claimCard(int $studentId, CarbonImmutable $from, CarbonImmutable $to): ReportCard
    {
        $now = now();

        DB::table('report_cards')->insertOrIgnore([
            'uuid' => (string) Str::uuid(),
            'student_user_id' => $studentId,
            'period_start' => $from->toDateString(),
            'period_end' => $to->toDateString(),
            'generated_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $card = ReportCard::query()
            ->where('student_user_id', $studentId)
            ->where('period_start', $from->toDateString())
            ->where('period_end', $to->toDateString())
            ->first();

        if ($card === null) {
            throw new RuntimeException(
                "Report card for student {$studentId} was neither inserted nor found."
            );
        }

        return $card;
    }

    /**
     * One slice per teacher, each graded by that teacher's own weights. A lone
     * null is an academy where one person teaches: everything there is theirs.
     *
     * ponytail: every teacher is tried for every student and an empty slice writes
     * nothing; ask which teachers the student met first if an academy grows large.
     *
     * @return list<TeacherSlice|null>
     */
    private function slicesOf(User $student, Workspace $workspace): array
    {
        $workspaceId = (int) $workspace->getKey();
        $ownerId = (int) $workspace->owner_user_id;

        $taught = DB::table('enrollments')
            ->join('courses', 'courses.id', '=', 'enrollments.course_id')
            ->where('enrollments.workspace_id', $workspaceId)
            ->where('enrollments.student_user_id', $student->getKey())
            ->distinct()
            ->get(['courses.id', 'courses.teacher_user_id'])
            ->groupBy(fn (object $course): int => (int) ($course->teacher_user_id ?? $ownerId));

        $teachers = TeachingMembers::query($workspaceId)->pluck('id')
            ->merge($taught->keys())
            ->push($ownerId)
            ->map(fn (mixed $id): int => (int) $id)
            ->unique();

        if ($teachers->count() === 1) {
            return [null];
        }

        return array_values($teachers->map(fn (int $teacher): TeacherSlice => new TeacherSlice(
            $teacher,
            $this->ids(($taught->get($teacher) ?? collect())->pluck('id')),
            $teacher === $ownerId,
        ))->all());
    }

    /** @return float|null the teacher's improvement rating, if they gave one */
    private function buildSegment(
        ReportCard $card,
        User $student,
        Workspace $workspace,
        CarbonImmutable $from,
        CarbonImmutable $to,
        StudentGradeDirectory $grades,
        SessionAttendanceDirectory $attendance,
        GradeWeighting $weighting,
        ?TeacherSlice $slice,
    ): ?float {
        $workspaceId = (int) $workspace->getKey();
        $teacherId = $slice->teacherId ?? (int) $workspace->owner_user_id;

        $official = $grades->officialGradesInPeriod($student, $workspaceId, $from, $to, $slice);
        $attendancePct = $attendance->attendanceShareInPeriod($student, $workspaceId, $from, $to, $slice);
        $review = $this->publishedReview($student, $workspaceId, $from, $to, $slice);

        $measured = [
            'exams' => $official['exams'],
            'homework' => $official['homework'],
            'attendance' => $attendancePct,
            // The teacher's own participation axis on a PUBLISHED assessment —
            // the only participation signal the product has. A draft is not an
            // opinion the teacher has stood behind, so it does not grade anybody.
            'participation' => $review === null ? null : $review->participation / 5 * 100,
        ];

        $result = $weighting->apply($measured, $this->weightsFor($workspaceId, $teacherId, $from, $to));

        // Nothing happened between this student and this teacher in the period.
        // No segment at all, rather than a row of nulls that reads on the page as
        // a teacher who taught them and reported nothing.
        if ($result['components'] === [] && $attendancePct === null) {
            return $review === null ? null : $review->improvement / 5 * 100;
        }

        ReportCardSegment::updateOrCreate(
            [
                'report_card_id' => $card->getKey(),
                'workspace_id' => $workspaceId,
                'teacher_user_id' => $teacherId,
            ],
            [
                'student_user_id' => $student->getKey(),
                'components' => $result['components'],
                'attendance_pct' => $attendancePct,
                'segment_pct' => $result['total'],
            ]
        );

        return $review === null ? null : $review->improvement / 5 * 100;
    }

    private function publishedReview(
        User $student,
        int $workspaceId,
        CarbonImmutable $from,
        CarbonImmutable $to,
        ?TeacherSlice $slice,
    ): ?PeriodicReview {
        return PeriodicReview::query()
            ->withoutGlobalScopes()
            ->where('workspace_id', $workspaceId)
            ->where('student_user_id', $student->getKey())
            ->whereNotNull('published_at')
            ->when($slice !== null, fn ($query) => $slice?->isOwner === true
                // The owner's own people: whoever is not writing for another teacher.
                ? $query->whereNotIn('teacher_user_id', $this->authorsBeside($workspaceId, $slice->teacherId))
                : $query->whereIn('teacher_user_id', $this->authorsFor($workspaceId, (int) $slice?->teacherId)))
            ->where('period_start', '>=', $from->toDateString())
            ->where('period_end', '<=', $to->toDateString())
            ->latest('period_end')
            ->first();
    }

    /** @return list<int> the teacher and the assistants who write for them */
    private function authorsFor(int $workspaceId, int $teacherId): array
    {
        return [$teacherId, ...$this->ids(AssistantAssignment::query()
            ->withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->where('teacher_user_id', $teacherId)
            ->pluck('assistant_user_id'))];
    }

    /** @return list<int> everybody who writes for a teacher other than the owner */
    private function authorsBeside(int $workspaceId, int $ownerId): array
    {
        return $this->ids(TeachingMembers::query($workspaceId)->whereKeyNot($ownerId)->pluck('id')
            ->merge(AssistantAssignment::query()
                ->withoutWorkspaceScope()
                ->where('workspace_id', $workspaceId)
                ->whereNotNull('teacher_user_id')
                ->where('teacher_user_id', '!=', $ownerId)
                ->pluck('assistant_user_id')));
    }

    /**
     * @param  Collection<int, mixed>  $ids
     * @return list<int>
     */
    private function ids(Collection $ids): array
    {
        return array_values($ids->map(static fn (mixed $id): int => (int) $id)->all());
    }

    /**
     * Which weighting applies to this teacher's segment: their own, then the
     * academy's, then a lone scheme on one of their courses, then equal weights.
     *
     * ⚠️ A SEGMENT SPANS EVERY COURSE THIS STUDENT TAKES WITH THIS TEACHER, so a
     * per-course scheme cannot be honoured when there are two of them: there is no
     * correct way to merge two weightings into one components blob. A colleague's
     * scheme is never read here at all.
     *
     * Equal weights rather than refusing to build: a teacher who never opened the
     * weights screen still taught the term, and a card that omits them entirely
     * would report their student as having studied with nobody.
     *
     * @return array<string, int>
     */
    private function weightsFor(int $workspaceId, int $teacherId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $schemes = GradingScheme::query()
            ->withoutGlobalScopes()
            ->where('workspace_id', $workspaceId)
            ->whereIn('teacher_user_id', [GradingScheme::ACADEMY, $teacherId])
            ->where('period_start', '<=', $to->toDateString())
            ->where('period_end', '>=', $from->toDateString())
            ->get();

        $whole = $schemes->where('course_id', GradingScheme::ALL_COURSES);
        $scheme = $whole->firstWhere('teacher_user_id', $teacherId) ?? $whole->first();

        if ($scheme !== null) {
            return $scheme->weights;
        }

        $theirs = Course::query()
            ->withoutWorkspaceScope()
            ->whereIn('id', $schemes->pluck('course_id'))
            ->where(fn ($query) => $query->where('teacher_user_id', $teacherId)->orWhereNull('teacher_user_id'))
            ->pluck('id');
        $lone = $schemes->whereIn('course_id', $theirs);

        return $lone->count() === 1 ? $lone->firstOrFail()->weights : GradingScheme::EQUAL_WEIGHTS;
    }

    /**
     * ⚠️ THE TOTALS ARE COMPUTED INSIDE THE PUBLISH CLAIM AND NOWHERE ELSE. A
     * total accumulated as each segment is written interleaves between two
     * workspaces and produces a number matching no set of segments at all — and
     * permanently, since nothing recomputes it. The conditional UPDATE is both
     * the check and the claim, the seat idiom; only the claimant renders the file,
     * so two overlapping runs cannot produce two PDFs of one card.
     *
     * @param  list<float>  $improvements
     */
    private function publish(ReportCard $card, array $improvements): void
    {
        $segments = ReportCardSegment::query()
            ->withoutGlobalScopes()
            ->where('report_card_id', $card->getKey())
            ->whereNotNull('segment_pct')
            ->pluck('segment_pct');

        // A flat mean of the teachers' grades: the platform has no basis for
        // weighting one teacher's term above another's, and inventing one would
        // be a judgement nobody made. Null when no teacher produced a grade.
        $overall = $segments->isEmpty()
            ? null
            : round((float) $segments->avg(), 2);

        $improvement = $improvements === []
            ? null
            : round(array_sum($improvements) / count($improvements), 2);

        $claimed = ReportCard::query()
            ->whereKey($card->getKey())
            ->whereNull('published_at')
            ->update([
                'published_at' => now(),
                'overall_pct' => $overall,
                'improvement_index' => $improvement,
                'updated_at' => now(),
            ]);

        if ($claimed === 1) {
            RenderReportCardJob::dispatch((int) $card->getKey());
        }
    }
}
