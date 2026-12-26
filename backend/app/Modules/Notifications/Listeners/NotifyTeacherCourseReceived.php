<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Listeners;

use App\Models\User;
use App\Modules\Courses\Events\CourseTransferred;
use App\Modules\Courses\Models\Course;
use App\Modules\Notifications\Actions\DispatchNotification;
use App\Modules\Notifications\Data\NotificationRequest;
use App\Modules\Notifications\Support\NotificationType;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;

/**
 * «أصبح كورس … معك» — the new teacher hears what came with it: the lessons now
 * on their calendar and the requests waiting on their answer. An owner who took
 * the course themselves already knows.
 */
class NotifyTeacherCourseReceived implements ShouldQueueAfterCommit
{
    public function __construct(
        private readonly DispatchNotification $dispatch,
    ) {}

    public function handle(CourseTransferred $event): void
    {
        // On a worker there is no workspace to scope by.
        $course = Course::query()->withoutWorkspaceScope()->find($event->courseId);
        $teacher = User::query()->find($event->teacherUserId);

        if ($event->actorUserId === $event->teacherUserId || ! $course instanceof Course || ! $teacher instanceof User) {
            return;
        }

        $this->dispatch->handle(new NotificationRequest(
            recipient: $teacher,
            type: NotificationType::CourseReceived,
            variables: [
                'course_title' => $course->title,
                'sessions' => (string) $event->movedSessions,
                'requests' => (string) $event->movedRequests,
            ],
            actionUrl: '/manage/courses/'.$course->uuid.'/content',
            workspaceId: $event->workspaceId,
        ));
    }
}
