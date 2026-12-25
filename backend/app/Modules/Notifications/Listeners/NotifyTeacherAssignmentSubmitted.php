<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Listeners;

use App\Models\User;
use App\Modules\Assessments\Events\AssignmentSubmitted;
use App\Modules\Assessments\Models\Assignment;
use App\Modules\Courses\Models\Course;
use App\Modules\Notifications\Actions\DispatchNotification;
use App\Modules\Notifications\Data\NotificationRequest;
use App\Modules\Notifications\Support\NotificationType;
use App\Shared\Contracts\AssistantScopeDirectory;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Work arrived — tell whoever set it.
 *
 * The recipient is the assignment's AUTHOR, not "the teacher": an assistant who
 * wrote the homework is the person who knows what they were expecting, and a
 * workspace may have several people who could plausibly be meant.
 */
class NotifyTeacherAssignmentSubmitted implements ShouldQueue
{
    public function __construct(
        private readonly DispatchNotification $dispatch,
        private readonly AssistantScopeDirectory $scope,
    ) {}

    public function handle(AssignmentSubmitted $event): void
    {
        $submission = $event->submission;
        $assignment = $submission->assignment;

        if ($assignment === null) {
            return;
        }

        $author = $this->recipient($assignment);
        $student = $submission->student;

        if ($author === null || $student === null) {
            return;
        }

        $this->dispatch->handle(new NotificationRequest(
            recipient: $author,
            type: NotificationType::AssignmentSubmitted,
            variables: [
                'student_name' => $student->name,
                'assignment_title' => $assignment->title,
            ],
            // ⚠️ THE LIST — `/manage/assignments/{uuid}` is not a route.
            actionUrl: '/manage/assignments',
            workspaceId: (int) $submission->workspace_id,
        ));
    }

    /**
     * Whoever wrote it, while the course is still theirs to act on; its teacher
     * after that (spec 043: a transferred course tells its new teacher).
     */
    private function recipient(Assignment $assignment): ?User
    {
        $author = User::query()->find($assignment->created_by);
        $course = $assignment->course_id === null
            ? null
            : Course::query()->withoutWorkspaceScope()->find($assignment->course_id);

        if ($course === null) {
            return $author;
        }

        $workspaceId = (int) $course->workspace_id;
        $still = $author !== null && ($course->teacherUserId() === (int) $author->getKey()
            || $this->scope->actsForWholeAcademy($author, $workspaceId)
            || ($this->scope->isAssistantIn($author, $workspaceId)
                && $this->scope->mayActOnCourse($author, $workspaceId, (int) $course->getKey())));

        return $still ? $author : $course->teacherUser();
    }
}
