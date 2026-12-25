<?php

declare(strict_types=1);

namespace App\Modules\Courses\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Courses\Actions\TransferCourse;
use App\Modules\Courses\Models\Course;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Spec 043 — «نقل الكورس», the owner's alone. */
class TransferCourseController extends Controller
{
    public function __invoke(Request $request, Course $course, TransferCourse $action): JsonResponse
    {
        $this->authorize('transfer', $course);

        $data = $request->validate(['teacher' => ['required', 'uuid']]);
        $teacher = $action->handle($this->currentUser($request), $course, (string) $data['teacher'])->teacherUser();

        return response()->json(['teacher' => $teacher === null ? null : [
            'uuid' => (string) $teacher->uuid,
            'name' => $teacher->name,
        ]]);
    }
}
