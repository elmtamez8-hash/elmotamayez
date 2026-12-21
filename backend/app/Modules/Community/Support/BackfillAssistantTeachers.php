<?php

declare(strict_types=1);

namespace App\Modules\Community\Support;

use Illuminate\Support\Facades\DB;

/**
 * Spec 043, FR-016أ (decision 2-ب) — links every assignment, live AND revoked
 * (a revived one keeps the column), whose `teacher_user_id` is still NULL:
 *
 *  1. the workspace's ONE teacher, when there is exactly one — course owners
 *     plus `teacher` members with no course yet; the owner only when nobody
 *     else teaches (an owner who teaches nothing does not make it two);
 *  2. else the one teacher every scope course belongs to;
 *  3. else NULL — paused until the owner picks.
 *
 * Reads `courses.teacher_user_id`, so it runs after `BackfillCourseTeachers`.
 */
final class BackfillAssistantTeachers
{
    public function __invoke(): int
    {
        $linked = 0;

        DB::table('assistant_assignments')
            ->whereNull('teacher_user_id')
            ->orderBy('id')
            ->select(['id', 'workspace_id'])
            ->chunkById(500, function ($assignments) use (&$linked): void {
                foreach ($assignments as $assignment) {
                    $teacher = $this->teacherFor((int) $assignment->id, (int) $assignment->workspace_id);

                    if ($teacher !== null) {
                        $linked += DB::table('assistant_assignments')
                            ->where('id', $assignment->id)
                            ->whereNull('teacher_user_id')
                            ->update(['teacher_user_id' => $teacher]);
                    }
                }
            });

        return $linked;
    }

    /** The 2-ب rule for one assignment — also what a new appointment is linked by until the invite names a teacher. */
    public function teacherFor(int $assignmentId, int $workspaceId): ?int
    {
        $teachers = DB::table('courses')
            ->where('workspace_id', $workspaceId)
            ->whereNull('deleted_at')
            ->whereNotNull('teacher_user_id')
            ->distinct()
            ->pluck('teacher_user_id');

        // Teachers with no course yet count too (a fresh academy), and only when
        // nobody teaches at all does the owner stand in — an owner who teaches
        // nothing beside a teacher who does must not make the count two.
        $teachers = $teachers->merge(
            DB::table('workspace_members')
                ->where('workspace_id', $workspaceId)
                ->where('role', 'teacher')
                ->whereNotIn('user_id', DB::table('assistant_assignments')
                    ->select('assistant_user_id')
                    ->where('workspace_id', $workspaceId)
                    ->whereNull('revoked_at'))
                ->pluck('user_id'),
        )->map(fn (mixed $id): int => (int) $id)->unique();

        if ($teachers->isEmpty()) {
            $owner = DB::table('workspaces')->where('id', $workspaceId)->value('owner_user_id');

            return $owner === null ? null : (int) $owner;
        }

        if ($teachers->count() === 1) {
            return (int) $teachers->first();
        }

        $scoped = DB::table('assistant_scopes')
            ->join('courses', 'courses.id', '=', 'assistant_scopes.course_id')
            ->where('assistant_scopes.assistant_assignment_id', $assignmentId)
            ->pluck('courses.teacher_user_id');

        if ($scoped->isEmpty() || $scoped->contains(null)) {
            return null;
        }

        $distinct = $scoped->unique();

        return $distinct->count() === 1 ? (int) $distinct->first() : null;
    }
}
