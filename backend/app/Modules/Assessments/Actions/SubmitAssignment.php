<?php

declare(strict_types=1);

namespace App\Modules\Assessments\Actions;

use App\Models\User;
use App\Modules\Assessments\Events\AssignmentSubmitted;
use App\Modules\Assessments\Models\Assignment;
use App\Modules\Assessments\Models\Submission;
use App\Modules\Assessments\Support\AssignmentAudience;
use App\Modules\Assessments\Support\AssignmentDeadline;
use App\Shared\Actions\Action;
use App\Shared\Contracts\SessionContentAccess;
use App\Shared\Traits\LogsActivity;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * A student hands work in (FR-044 · FR-045 · FR-047).
 *
 * ⚠️ THE STATE IS STAMPED AT THE MOMENT IT HAPPENS AND NEVER RECOMPUTED. A
 * teacher who softens the deadline in week ten must not turn week three's late
 * hand-ins into punctual ones — and one who tightens it must not do the reverse.
 * `state` and `late_by_minutes` are a record of an event, not a view of a policy.
 *
 * ⚠️ AND THE DEADLINE IT IS MEASURED AGAINST IS THE STUDENT'S OWN. FR-047 says a
 * hand-in inside an extension is not late; measuring against the raw `due_at`
 * would mark the one student the extension was granted for, which is the whole
 * failure the extension exists to prevent.
 */
class SubmitAssignment extends Action
{
    use LogsActivity;

    public function __construct(
        private readonly AssignmentDeadline $deadlines,
    ) {}

    /**
     * @throws DomainException when the assignment is not open, the payload does not
     *                         match its type, or the work has already been marked
     */
    public function handle(Assignment $assignment, User $student, ?string $answerText = null, ?UploadedFile $file = null): Submission
    {
        if (! $assignment->isPublished()) {
            throw new DomainException('هذا الواجب لم يُنشر بعد.');
        }

        /*
        | ⛔ ٠٣٥ · FR-008 — THE HOMEWORK OF A SESSION IS PART OF THAT SESSION.
        | `assignments.class_session_id` is the link and it is asked HERE rather
        | than only on the screen: hiding a control is not a guard, and this
        | Action is what the seeder, the panel and the API all reach.
        |
        | ⚠️ AND IT SITS ABOVE THE DEADLINE, NOT BESIDE IT. Answered in the wrong
        | order, a locked-out student would be told their work is late — a
        | sentence about a paper they were never able to open.
        */
        if ($assignment->class_session_id !== null
            && ! app(SessionContentAccess::class)
                ->mayOpenSessionContent($student, (int) $assignment->class_session_id)) {
            throw new DomainException('محتوى هذه الحصة مقفول — افتحه بخصم حصة من رصيدك.');
        }

        /*
        | ⛔ ٠٢٦ — THE AUDIENCE OF THE ITEM THAT PLACES IT, asked here and not
        | only on the list: hiding a row is not a guard, and this Action is what
        | every caller reaches. Above the deadline for the reason the session
        | check is: a hidden homework must not answer «late».
        |
        | ⚠️ And the sentence reveals nothing — the row is already dropped from
        | the curriculum and the list, so whoever reaches this line typed the
        | uuid, and «this is for another group» would confirm it exists.
        */
        if (AssignmentAudience::hides($student, $assignment)) {
            throw new DomainException('هذا الواجب غير متاح حالياً.');
        }

        if ($assignment->submission_type === Assignment::TYPE_FILE && $file === null) {
            throw new DomainException('هذا الواجب يُسلَّم ملفاً.');
        }

        if ($assignment->submission_type !== Assignment::TYPE_FILE && ($answerText === null || trim($answerText) === '')) {
            throw new DomainException('اكتب إجابتك قبل التسليم.');
        }

        $studentId = (int) $student->getKey();
        $existing = Submission::query()->withoutWorkspaceScope()
            ->where('assignment_id', $assignment->getKey())
            ->where('student_user_id', $studentId)
            ->first();

        /*
        | ⚠️ RESUBMISSION IS ALLOWED UNTIL IT IS MARKED, AND REFUSED AFTER. A
        | student who spots a mistake ten minutes later should fix it; a student
        | who replaces the file the teacher has already read and scored is
        | rewriting the evidence behind a mark that has been told to them.
        */
        if ($existing?->isGraded() === true) {
            throw new DomainException('صُحّح هذا التسليم، فلا يُستبدل.');
        }

        $deadline = $this->deadlines->effectiveFor($assignment, $studentId, $existing);
        $lateMinutes = $this->deadlines->lateByMinutes($deadline);

        if ($lateMinutes > 0 && ! $assignment->acceptsLate()) {
            throw new DomainException('انقضى موعد التسليم، وهذا الواجب لا يقبل المتأخر.');
        }

        $values = [
            'state' => $lateMinutes > 0 ? Submission::STATE_LATE : Submission::STATE_ON_TIME,
            'answer_text' => $assignment->submission_type === Assignment::TYPE_FILE ? null : $answerText,
            'submitted_at' => now(),
            'late_by_minutes' => $lateMinutes,
        ];

        $submission = DB::transaction(function () use ($assignment, $studentId, $existing, $values): Submission {
            if ($existing === null) {
                /*
                | ⚠️ TWO TAPS ON A FIRST HAND-IN BOTH READ NULL. The insert is
                | still the right move — there is nothing to claim — but the
                | loser of the race hits `unique(assignment_id, student_user_id)`
                | and a bare QueryException is a raw 500 on the student's screen,
                | which this codebase forbids outright. Catching it and falling
                | through to the claim turns a collision into what it actually
                | is: a second hand-in against a row that now exists.
                */
                try {
                    return Submission::create([
                        'workspace_id' => $assignment->workspace_id,
                        'assignment_id' => $assignment->getKey(),
                        'student_user_id' => $studentId,
                        ...$values,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    $existing = Submission::query()->withoutWorkspaceScope()
                        ->where('assignment_id', $assignment->getKey())
                        ->where('student_user_id', $studentId)
                        ->sole();
                }
            }

            /*
            | ⚠️ THE SWEEP MAY HAVE WRITTEN THIS ROW LAST NIGHT. Claiming it with
            | `WHERE submitted_at IS NULL` in the same statement that fills it is
            | what makes a hand-in and a second tap not become two; a false
            | return is not a failure here, it means the row already carries a
            | hand-in and this is a replacement of it.
            */
            if (! $existing->claimForSubmission($values)) {
                // Asked in the write: a grade may land after the check above.
                $written = Submission::query()->withoutWorkspaceScope()
                    ->whereKey($existing->getKey())->whereNull('graded_at')->update($values);

                if ($written === 0) {
                    throw new DomainException('صُحّح هذا التسليم، فلا يُستبدل.');
                }
            }

            return $existing->refresh();
        });

        if ($file !== null) {
            // On the private disk, single file: a resubmission replaces rather
            // than accumulating copies nobody can tell apart (FR-048).
            $submission->addMedia($file)->toMediaCollection('submission');
        }

        $this->logActivity('assignment.submitted', $submission, [
            'state' => $submission->state,
            'late_by_minutes' => $submission->late_by_minutes,
        ]);

        event(new AssignmentSubmitted($submission));

        return $submission;
    }
}
