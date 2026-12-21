<?php

declare(strict_types=1);

namespace App\Modules\Courses\Support;

use Illuminate\Support\Facades\DB;

/**
 * Spec 043, FR-020 — stamps `courses.teacher_user_id` on rows still NULL:
 *
 *  1. the creator, when they TEACH here now (`teacher`/`tenant-owner` pivot,
 *     no live assistant assignment);
 *  2. else the user behind `teacher_profile_id` when that user is a current
 *     NON-owner `teacher` — the owner's profile is `CourseTeacherProfile`'s
 *     pricing fallback and never names a teacher;
 *  3. else NULL: «بلا مدرس», the owner's to place.
 *
 * `DB::table`, so soft-deleted courses are stamped too (a restore must not come
 * back unowned). `chunkById` over a predicate the walk does not shrink: a row
 * that stays NULL is passed, not re-read. Idempotent — only NULL rows are read.
 *
 * `$creatorRuleOnly` is the batch-B re-run for courses the old code created in
 * A's deploy window: rule 1 alone, anything else stays NULL.
 */
final class BackfillCourseTeachers
{
    public function __invoke(bool $creatorRuleOnly = false): int
    {
        $stamped = 0;

        DB::table('courses')
            ->whereNull('teacher_user_id')
            ->orderBy('id')
            ->select(['id', 'workspace_id', 'created_by', 'teacher_profile_id'])
            ->chunkById(500, function ($courses) use (&$stamped, $creatorRuleOnly): void {
                foreach ($courses as $course) {
                    $teacher = $this->teacherFor(
                        (int) $course->workspace_id,
                        $course->created_by === null ? null : (int) $course->created_by,
                        $creatorRuleOnly || $course->teacher_profile_id === null ? null : (int) $course->teacher_profile_id,
                    );

                    if ($teacher !== null) {
                        $stamped += DB::table('courses')
                            ->where('id', $course->id)
                            ->whereNull('teacher_user_id')
                            ->update(['teacher_user_id' => $teacher]);
                    }
                }
            });

        return $stamped;
    }

    private function teacherFor(int $workspaceId, ?int $creatorId, ?int $profileId): ?int
    {
        if ($creatorId !== null && $this->teaches($workspaceId, $creatorId, ['teacher', 'tenant-owner'])) {
            return $creatorId;
        }

        if ($profileId === null) {
            return null;
        }

        $profileUser = DB::table('teacher_profiles')->where('id', $profileId)->value('user_id');

        if ($profileUser === null) {
            return null;
        }

        $owner = DB::table('workspaces')->where('id', $workspaceId)->value('owner_user_id');

        return (int) $profileUser !== (int) $owner && $this->teaches($workspaceId, (int) $profileUser, ['teacher'])
            ? (int) $profileUser
            : null;
    }

    /** @param list<string> $roles */
    private function teaches(int $workspaceId, int $userId, array $roles): bool
    {
        $member = DB::table('workspace_members')
            ->where('workspace_id', $workspaceId)
            ->where('user_id', $userId)
            ->whereIn('role', $roles)
            ->exists();

        return $member && ! DB::table('assistant_assignments')
            ->where('workspace_id', $workspaceId)
            ->where('assistant_user_id', $userId)
            ->whereNull('revoked_at')
            ->exists();
    }
}
