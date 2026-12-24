<?php

declare(strict_types=1);

namespace App\Modules\Courses\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Courses\Actions\ManageCourseJoinLink;
use App\Modules\Courses\Models\Course;
use Illuminate\Http\JsonResponse;

/** `/courses/{course}/join-link` — the teacher's half. The student's is `EnrollmentController::join`. */
final class CourseJoinLinkController extends Controller
{
    public function show(Course $course): JsonResponse
    {
        $this->authorize('manageJoinLink', $course);

        return $this->answer($course);
    }

    /** Create it, or replace it — the old link stops working. */
    public function store(Course $course, ManageCourseJoinLink $action): JsonResponse
    {
        $this->authorize('manageJoinLink', $course);

        return $this->answer($action->handle($course, true));
    }

    public function destroy(Course $course, ManageCourseJoinLink $action): JsonResponse
    {
        $this->authorize('manageJoinLink', $course);

        return $this->answer($action->handle($course, false));
    }

    private function answer(Course $course): JsonResponse
    {
        return response()->json(['data' => ['token' => $course->join_token]]);
    }
}
