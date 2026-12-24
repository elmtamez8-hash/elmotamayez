<?php

declare(strict_types=1);

namespace App\Modules\Assessments\Support;

use App\Models\User;
use App\Modules\Assessments\Models\Question;
use App\Modules\Courses\Models\Lesson;
use App\Modules\Courses\Support\LessonAudience;
use App\Shared\Contracts\EnrollmentDirectory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * What a student may be practised on, and what must be held back (FR-022أ).
 *
 * ⚠️ THE EXAM THEY HAVE NOT SAT YET IS SUBTRACTED, AND THIS IS THE WHOLE REASON
 * THE CLASS EXISTS. One bank question serves several exams, so a question the
 * student got wrong last month can also be sitting in next week's paper. Practise
 * it and the platform marks it instantly and shows the explanation (FR-024) —
 * which is the exam, with its answers, handed over a week early.
 *
 * Shared rather than inlined in one action: "test me on my mistakes" and the
 * self-generated exam draw from the same bank and need the identical subtraction.
 * Two copies of this rule is one copy that will be forgotten when a third caller
 * appears.
 */
class PracticePool
{
    /** @var array<string, list<int>> */
    private array $hiddenLessons = [];

    public function __construct(
        private readonly EnrollmentDirectory $enrollments,
    ) {}

    /**
     * Every question this student may be practised on with this teacher.
     *
     * ⚠️ ONE SPELLING, BECAUSE TWO READERS ASK IT. `BuildSelfExam` draws the
     * paper from this and `PracticeFilterOptions` derives the pickers from it —
     * and a picker assembled beside the query it filters is the defect spec 009's
     * leaderboard paid for: options the API then answers `403`, and options it
     * would have allowed left out. Whatever narrows the pool narrows the choices
     * on the same line.
     *
     * @param  string|null  $courseUuid  narrow to one course; a uuid that names
     *                                   nothing here matches NOTHING rather than
     *                                   quietly returning the unfiltered pool
     * @param  string|null  $subjectUuid  narrow to one subject across courses
     * @return Builder<Question>
     */
    public function questionsFor(int $workspaceId, User $student, ?string $courseUuid = null, ?string $subjectUuid = null): Builder
    {
        $courseIds = $this->enrollments->activeCourseIdsFor($student);

        $lessons = Lesson::query()
            ->withoutWorkspaceScope()
            // Repeated on the lessons: `activeCourseIdsFor` answers across every
            // teacher the student studies with, and one paper is one bank.
            ->where('workspace_id', $workspaceId)
            ->whereIn('course_id', $courseIds === [] ? [0] : $courseIds)
            // A draft or withdrawn lesson is not practised from.
            ->visibleToStudents();

        if ($courseUuid !== null && $courseUuid !== '') {
            $lessons->whereHas('course', fn ($course) => $course->where('uuid', $courseUuid));
        }

        // The subject reaches through the course, so «الرياضيات» gathers every
        // course of it in this bank rather than needing one pick per course.
        if ($subjectUuid !== null && $subjectUuid !== '') {
            $lessons->whereHas('course.subject', fn ($subject) => $subject->where('uuid', $subjectUuid));
        }

        return Question::query()
            ->withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->whereIn('lesson_id', $lessons->select('id'))
            ->where('is_active', true)
            // Marked the moment it is handed in (FR-024), which an essay cannot be.
            ->where('type', '!=', 'essay')
            /*
            | ⚠️ A SUBQUERY, NOT AN ARRAY OF IDS. The array form pulls every
            | question in every published exam of this bank into PHP and sends
            | them back as bind parameters — a constant number of queries whose
            | PAYLOAD grows linearly with the bank, on the hottest read the module
            | has. Spec 012's adaptive path asks this once per question served.
            */
            ->whereNotIn('id', $this->withheldQuestionIdsQuery($workspaceId, (int) $student->getKey()))
            /*
            | ⛔ ٠٢٦ · FR-020 — **وما أُخفيَ عن الطالبِ لا يُدرَّبُ عليه.** سؤالٌ
            | من درسٍ مقصورٍ على مجموعةٍ أخرى، أو من درسٍ مربوطٍ بحصّةٍ لم تُعقَدْ
            | بعدُ، يُقدَّمُ هنا **ومعه شرحُه** (FR-024) — أي المادّةُ التي
            | ضيَّقَها المدرّسُ أو أجَّلَها، مسلَّمةً من بابٍ آخر.
            */
            ->whereNotIn('lesson_id', $this->hiddenLessonIds($workspaceId, $student));
    }

    /** Whether this question now sits on a published exam the student has not finished: mark it, show no key. */
    public function isWithheld(int $workspaceId, int $studentId, int $questionId): bool
    {
        return $this->withheldQuestionIdsQuery($workspaceId, $studentId)->where('i.question_id', $questionId)->exists();
    }

    /**
     * معرّفاتُ الدروسِ المخفيّةِ عن هذا الطالبِ في هذا البنك.
     *
     * ⚠️ **يُحفَظُ الجوابُ لعمرِ هذا الكائن، ولهذا الكائنُ يُحقَنُ ولا يُربَط.**
     * `AdaptiveLadder` يسألُ {@see questionsFor()} لكلِّ سؤالٍ يُقدَّم، فقراءةٌ
     * جديدةٌ في كلِّ نداءٍ ميزانيّةُ استعلاماتٍ تنمو بعددِ الأسئلة — والمِيزانيّاتُ
     * في `AdaptiveQueryBudgetTest` تقيسُ ذلكَ بالضبط.
     *
     * @return list<int>
     */
    public function hiddenLessonIds(int $workspaceId, User $student): array
    {
        $key = $workspaceId.':'.$student->getKey();

        return $this->hiddenLessons[$key] ??= array_values(LessonAudience::hiddenLessons(
            $student,
            Lesson::query()->withoutWorkspaceScope()->where('workspace_id', $workspaceId),
        )->map(static fn (Lesson $lesson): int => (int) $lesson->getKey())->all());
    }

    /**
     * Question ids this student must not be practised on right now.
     *
     * Kept as an array for `BuildPracticeFromMistakes`, which intersects it in
     * PHP against a set it already holds. It delegates rather than repeating the
     * predicate: two spellings of «what must be held back» is one spelling that
     * will be forgotten.
     *
     * @return list<int>
     */
    public function withheldQuestionIds(int $workspaceId, int $studentId): array
    {
        $ids = [];

        foreach ($this->withheldQuestionIdsQuery($workspaceId, $studentId)->pluck('i.question_id') as $id) {
            $ids[] = (int) $id;
        }

        return $ids;
    }

    /**
     * The same set, as a query that can be nested inside another.
     */
    public function withheldQuestionIdsQuery(int $workspaceId, int $studentId): QueryBuilder
    {
        /*
        | ⛔ AN EXAM RELEASES ITS KEY WHEN IT IS DONE WITH — PASSED, OR EVERY
        | ATTEMPT SPENT — never at the first submitted attempt (owner decision
        | 2026-10-29). This used to read «any submitted attempt», on the grounds
        | that a student who failed has seen the questions anyway. But seeing a
        | question is not seeing its ANSWER: on a two-attempt exam the first
        | failure printed the key in the notebook, the second attempt scored 100,
        | and the course certificate issued (QA run, 2026-10-29). Held back until
        | the student cannot sit the paper again, the key protects the attempts
        | that are left and blocks nothing a student can still be graded on.
        |
        | Submitted attempts only: an attempt still open is not «spent». Grouped
        | by the exam alone with every other column aggregated, so MySQL's
        | ONLY_FULL_GROUP_BY accepts it (docs/gotchas/database.md).
        |
        | Nested rather than plucked: `exam_id` is filtered NOT NULL here, so the
        | `NOT IN` below can never meet the NULL that would make it match nothing.
        */
        $satExamIds = DB::table('exam_attempts as a')
            ->join('exams as x', 'x.id', '=', 'a.exam_id')
            ->select('a.exam_id')
            ->where('a.workspace_id', $workspaceId)
            ->where('a.student_user_id', $studentId)
            ->where('a.is_practice', false)
            ->whereNotNull('a.exam_id')
            ->whereNotNull('a.submitted_at')
            ->groupBy('a.exam_id')
            ->havingRaw('MAX(CASE WHEN a.passed = 1 THEN 1 ELSE 0 END) = 1 OR COUNT(*) >= MAX(x.max_attempts)');

        return DB::table('exam_items as i')
            ->join('exams as e', 'e.id', '=', 'i.exam_id')
            ->select('i.question_id')
            ->where('i.workspace_id', $workspaceId)
            ->where('e.status', 'published')
            ->whereNotIn('i.exam_id', $satExamIds)
            ->distinct();
    }
}
