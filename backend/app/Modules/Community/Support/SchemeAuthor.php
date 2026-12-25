<?php

declare(strict_types=1);

namespace App\Modules\Community\Support;

use App\Models\User;
use App\Modules\Community\Models\GradingScheme;
use App\Shared\Contracts\AssistantScopeDirectory;

/** Whose weights a person reads and writes: the academy's, or one teacher's. */
final class SchemeAuthor
{
    /** Null: they may set nobody's (an assistant on some courses only, or paused). */
    public static function writes(User $user, int $workspaceId): ?int
    {
        $directory = app(AssistantScopeDirectory::class);

        if ($directory->mayActOnCourse($user, $workspaceId, null)) {
            return GradingScheme::ACADEMY;
        }

        if (! $directory->isAssistantIn($user, $workspaceId)) {
            return (int) $user->getKey();
        }

        $teacher = User::query()->find($directory->linkedTeacherOf($user, $workspaceId));

        if ($teacher === null || array_diff(
            $directory->scopedCourseIdsFor($teacher, $workspaceId) ?? [],
            $directory->scopedCourseIdsFor($user, $workspaceId) ?? [],
        ) !== []) {
            return null;
        }

        // The owner's weights are the academy's, and only its own people set those.
        return $directory->mayActOnCourse($teacher, $workspaceId, null) ? null : (int) $teacher->getKey();
    }
}
