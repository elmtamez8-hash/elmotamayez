<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Listeners;

use App\Models\User;
use App\Modules\Courses\Events\CourseTransferred;
use App\Modules\Courses\Models\Course;
use App\Modules\Notifications\Actions\DispatchNotification;
use App\Modules\Notifications\Data\NotificationRequest;
use App\Modules\Notifications\Support\NotificationType;
use App\Shared\Contracts\EnrollmentDirectory;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;

/**
 * «كورسك أصبح مع …» — to the students who can still open the course, and to
 * nobody whose enrolment has ended. The bell alone: not a guardian's message.
 */
class NotifyStudentsCourseTeacherChanged implements ShouldQueueAfterCommit
{
    public function __construct(
        private readonly DispatchNotification $dispatch,
        private readonly EnrollmentDirectory $enrollments,
    ) {}

    public function handle(CourseTransferred $event): void
    {
        // On a worker there is no workspace to scope by.
        $course = Course::query()->withoutWorkspaceScope()->find($event->courseId);
        $teacher = User::query()->find($event->teacherUserId);

        if (! $course instanceof Course || ! $teacher instanceof User) {
            return;
        }

        $students = $this->enrollments->activeStudentIdsFor($event->workspaceId, $event->courseId);

        foreach (User::query()->whereIn('id', $students)->lazyById() as $student) {
            $this->dispatch->handle(new NotificationRequest(
                recipient: $student,
                type: NotificationType::CourseTeacherChanged,
                variables: ['course_title' => $course->title, 'teacher_name' => $teacher->name],
                actionUrl: '/enrollments/'.$course->uuid,
                subject: $student,
                workspaceId: $event->workspaceId,
            ));
        }
    }
}
