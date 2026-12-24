<?php

declare(strict_types=1);

namespace App\Modules\Assessments\Policies;

use App\Models\User;
use App\Modules\Assessments\Models\ExamItem;
use App\Modules\Assessments\Models\Question;
use App\Modules\Courses\Models\Lesson;
use App\Modules\Tenancy\Support\Permissions;
use App\Policies\BasePolicy;
use App\Shared\Contracts\AssistantScopeDirectory;
use App\Shared\Support\StaffScope;
use Illuminate\Auth\Access\Response;

/**
 * Who may read the bank, and who may write to it.
 *
 * ⚠️ THE TWO PERMISSIONS ARE NOT INTERCHANGEABLE. `BANK_VIEW` is browsing and
 * searching — what an assistant building a lesson needs. `QUESTIONS_MANAGE` is
 * authorship over a library shared by every exam in the workspace, which is why
 * spec 008 took it off the assistant role and left the read half behind. Reading
 * one gate for both abilities silently restores what that split removed.
 */
class QuestionPolicy extends BasePolicy
{
    public function viewAny(User $user): Response
    {
        return $user->can(Permissions::BANK_VIEW)
            ? Response::allow()
            : Response::deny();
    }

    public function view(User $user, Question $question): Response
    {
        if (($workspaceCheck = $this->belongsToCurrentWorkspace($question))->denied()) {
            return $workspaceCheck;
        }

        if (! $user->can(Permissions::BANK_VIEW)) {
            return Response::deny();
        }

        // Spec 043 — the lesson's course, or an exam of a course in scope.
        return $this->mayReach($user, $question, viaExams: true) ? Response::allow() : StaffScope::rowRefusal();
    }

    public function create(User $user): Response
    {
        return $user->can(Permissions::QUESTIONS_MANAGE)
            ? Response::allow()
            : Response::deny();
    }

    public function update(User $user, Question $question): Response
    {
        if (($workspaceCheck = $this->belongsToCurrentWorkspace($question))->denied()) {
            return $workspaceCheck;
        }

        if (! $user->can(Permissions::QUESTIONS_MANAGE)) {
            return Response::deny();
        }

        // Spec 043 — writing is the lesson's course alone: a question shared into
        // a colleague's exam is still the lesson's teacher's to change.
        return $this->mayReach($user, $question, viaExams: false) ? Response::allow() : StaffScope::rowRefusal();
    }

    /**
     * Taking a question out of circulation.
     *
     * FR-005: a question with recorded attempts is disabled, never deleted, and
     * the ability is named `disable` rather than `delete` so that no caller can
     * reach a hard delete by asking for the ability Laravel's resource
     * conventions hand out by default. `delete` has no method here, and a policy
     * with no matching method denies.
     */
    public function disable(User $user, Question $question): Response
    {
        return $this->update($user, $question);
    }

    /**
     * Putting a bank question into an exam.
     *
     * The exam side is checked separately (`ExamPolicy::manageQuestions`): one
     * question and one exam are two rows that can belong to two workspaces, and
     * a single check would authorise whichever of them the caller happens to own.
     */
    public function include(User $user, Question $question): Response
    {
        return $this->view($user, $question);
    }

    /**
     * Spec 043 — a bank question follows its lesson's course. A question with no
     * lesson and in no exam is the owner's (Q2): `mayActOnCourse(…, null)`.
     */
    private function mayReach(User $user, Question $question, bool $viaExams): bool
    {
        $scope = app(AssistantScopeDirectory::class);
        $workspaceId = (int) $question->workspace_id;
        $scoped = $scope->scopedCourseIdsFor($user, $workspaceId);

        if ($scoped === null) {
            return true;
        }

        $courseId = $question->lesson_id === null ? null : Lesson::query()
            ->withoutWorkspaceScope()
            ->whereKey($question->lesson_id)
            ->value('course_id');

        if ($courseId !== null && in_array((int) $courseId, $scoped, true)) {
            return true;
        }

        $examCourses = ExamItem::query()
            ->withoutWorkspaceScope()
            ->join('exams', 'exams.id', '=', 'exam_items.exam_id')
            ->where('exam_items.question_id', $question->getKey());

        if ($viaExams && (clone $examCourses)->whereIn('exams.course_id', $scoped)->exists()) {
            return true;
        }

        return $question->lesson_id === null
            && ! $examCourses->exists()
            && $scope->mayActOnCourse($user, $workspaceId, null);
    }
}
