<?php

declare(strict_types=1);

namespace App\Modules\Courses\Actions;

use App\Modules\Courses\Models\Course;
use App\Shared\Actions\Action;
use App\Shared\Traits\LogsActivity;
use Illuminate\Support\Str;

/**
 * Creates, renews or switches off a course's join link — the ONE writer of
 * `courses.join_token`. A renewal replaces the token, so the old link is dead at
 * once; students who already joined keep their enrolment.
 *
 * Who may call this is `CoursePolicy::manageJoinLink`, asked by the caller. What
 * the link opens is decided when it is USED (`EnrollmentController::join`).
 */
final class ManageCourseJoinLink extends Action
{
    use LogsActivity;

    public function handle(Course $course, bool $enabled): Course
    {
        $course->forceFill(['join_token' => $enabled ? Str::random(40) : null])->save();

        // Never the token: the activity log is read by more people than the link.
        $this->logActivity($enabled ? 'course.join_link_renewed' : 'course.join_link_disabled', $course);

        return $course;
    }
}
