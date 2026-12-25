<?php

declare(strict_types=1);

namespace App\Modules\Community\Support;

use App\Models\User;
use App\Modules\Community\Data\ThreadTarget;
use App\Modules\Courses\Models\Course;
use App\Modules\Learning\Models\Enrollment;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Support\TeachingMembers;
use App\Shared\Contracts\AssistantScopeDirectory;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/** Which teacher a private thread is with, from who opens it and where they stood. */
final class ThreadTeacher
{
    public function __construct(private readonly AssistantScopeDirectory $assistants) {}

    public function resolve(User $actor, Workspace $workspace, User $student, ThreadTarget $target): int
    {
        $workspaceId = (int) $workspace->getKey();
        $ownerId = (int) $workspace->owner_user_id;

        // Staff write as themselves, an assistant for the teacher they work with.
        if (! $actor->is($student)) {
            if ($this->assistants->isAssistantIn($actor, $workspaceId)) {
                return $this->assistants->linkedTeacherOf($actor, $workspaceId) ?? $ownerId;
            }
            if ($this->teaches($workspaceId, (int) $actor->getKey())) {
                return (int) $actor->getKey();
            }
        }

        if ($target->courseUuid !== null) {
            $course = Course::query()->withoutWorkspaceScope()
                ->where('workspace_id', $workspaceId)
                ->where('uuid', $target->courseUuid)
                ->first() ?? throw new ModelNotFoundException('لم نجد هذا الكورس.');

            return $course->teacher_user_id === null ? $ownerId : (int) $course->teacher_user_id;
        }

        if ($target->teacherProfileUuid !== null) {
            $teacher = DB::table('teacher_profiles')->where('uuid', $target->teacherProfileUuid)->value('user_id')
                ?? throw new ModelNotFoundException('لم نجد هذا المدرّس.');

            return $this->teaches($workspaceId, (int) $teacher) ? (int) $teacher : $ownerId;
        }

        return $this->onlyTeacherOf($workspaceId, (int) $student->getKey()) ?? $ownerId;
    }

    /** The one teacher a student studies with here; null for none, several or an unassigned course. */
    public function onlyTeacherOf(int $workspaceId, int $studentId): ?int
    {
        $teachers = DB::table('enrollments')
            ->join('courses', 'courses.id', '=', 'enrollments.course_id')
            ->where('enrollments.workspace_id', $workspaceId)
            ->where('enrollments.student_user_id', $studentId)
            ->whereIn('enrollments.status', Enrollment::GRANTING_STATUSES)
            ->distinct()
            ->pluck('courses.teacher_user_id');

        return $teachers->count() === 1 && $teachers->first() !== null ? (int) $teachers->first() : null;
    }

    private function teaches(int $workspaceId, int $userId): bool
    {
        return TeachingMembers::query($workspaceId)->whereKey($userId)->exists();
    }
}
