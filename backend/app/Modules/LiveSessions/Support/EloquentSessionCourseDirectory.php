<?php

declare(strict_types=1);

namespace App\Modules\LiveSessions\Support;

use App\Modules\LiveSessions\Models\ClassSession;
use App\Shared\Contracts\SessionCourseDirectory;
use Illuminate\Support\Facades\DB;

/**
 * LiveSessions' answer to «which course is this session in?».
 *
 * Read without the workspace scope: the caller has already pinned the
 * workspace (the asset's own), and a scoped read that came back empty under a
 * mismatched context would read as «no course» — which refuses a confined
 * assistant their OWN course's recording.
 */
class EloquentSessionCourseDirectory implements SessionCourseDirectory
{
    public function isSessionOwner(string $ownerType): bool
    {
        return $ownerType === ClassSession::class;
    }

    public function courseIdForSession(int $classSessionId): ?int
    {
        $courseId = ClassSession::query()
            ->withoutWorkspaceScope()
            ->whereKey($classSessionId)
            ->value('course_id');

        return $courseId === null ? null : (int) $courseId;
    }

    public function calendarUserIdForSession(int $classSessionId): ?int
    {
        $userId = DB::table('class_sessions')
            ->join('teacher_profiles', 'teacher_profiles.id', '=', 'class_sessions.teacher_profile_id')
            ->where('class_sessions.id', $classSessionId)
            ->value('teacher_profiles.user_id');

        return $userId === null ? null : (int) $userId;
    }
}
