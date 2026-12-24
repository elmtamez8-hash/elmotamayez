<?php

declare(strict_types=1);

namespace App\Modules\Assessments\Support;

use App\Models\User;
use App\Modules\Courses\Models\Course;
use App\Modules\Courses\Models\Lesson;
use App\Shared\Contracts\AssistantScopeDirectory;
use App\Shared\Support\StaffScope;
use App\Shared\Support\WorkspaceContext;
use App\Shared\Support\WorkspaceRules;
use Illuminate\Validation\ValidationException;

/**
 * Where a bank question lives: a course, and one of its lessons when known.
 *
 * One rule for the three doors that place one (typed by hand, a file, many at
 * once): a course of the writer's own — 404 for a colleague's — and none at all
 * only for whoever runs the academy (spec 043, owner decision 2026-12-25).
 */
final class QuestionPlacement
{
    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'course_id' => ['nullable', 'uuid', WorkspaceRules::exists('courses', 'uuid')],
            'lesson_id' => ['nullable', 'uuid', WorkspaceRules::exists('lessons', 'uuid')],
        ];
    }

    /** @return array{course_id: int|null, lesson_id: int|null} */
    public static function resolve(?User $user, ?string $course, ?string $lesson): array
    {
        $courseId = blank($course) ? null : (int) Course::query()->where('uuid', $course)->valueOrFail('id');
        $lessonId = null;

        if (! blank($lesson)) {
            $row = Lesson::query()->where('uuid', $lesson)->firstOrFail(['id', 'course_id']);

            if ($courseId !== null && $courseId !== (int) $row->course_id) {
                throw ValidationException::withMessages(['lesson_id' => 'هذا الدرس ليس من الكورس المختار.']);
            }

            [$courseId, $lessonId] = [(int) $row->course_id, (int) $row->getKey()];
        }

        $workspaceId = app(WorkspaceContext::class)->id();

        if ($user !== null && $workspaceId !== null
            && ! app(AssistantScopeDirectory::class)->mayActOnCourse($user, $workspaceId, $courseId)) {
            $courseId === null ? StaffScope::pickYourCourse('course_id') : StaffScope::abortUnlessReachable(false);
        }

        return ['course_id' => $courseId, 'lesson_id' => $lessonId];
    }
}
