<?php

declare(strict_types=1);

namespace App\Modules\Community\Support;

use App\Models\User;
use App\Modules\Community\Models\Conversation;
use App\Shared\Contracts\AssistantScopeDirectory;

/**
 * Whose private thread this is on the staff side (spec 043, FR-012a): its teacher,
 * the assistants who work for that teacher, and whoever runs the whole academy.
 *
 * ⚠️ A colleague who shares the student is NOT among them: the thread is asked for
 * its teacher, never the student for their courses. The student is asked about for
 * an assistant on some courses only. It narrows; membership and `chat.reply` are
 * the caller's to ask.
 */
final class ThreadStaff
{
    public function __construct(private readonly AssistantScopeDirectory $assistants) {}

    public function allows(User $user, Conversation $conversation): bool
    {
        $workspaceId = (int) $conversation->workspace_id;
        $teacherId = $conversation->threadTeacherId();

        return $this->assistants->mayActOnSession($user, $workspaceId, null, $teacherId)
            || ($this->assistants->linkedTeacherOf($user, $workspaceId) === $teacherId
                && $this->assistants->mayActOnStudent($user, $workspaceId, (int) $conversation->student_user_id));
    }

    /** The teacher whose threads a reader's list is cut to; null = the whole academy. */
    public function listedTeacher(User $user, int $workspaceId): ?int
    {
        return $this->assistants->scopedCourseIdsFor($user, $workspaceId) === null
            ? null
            : ($this->assistants->isAssistantIn($user, $workspaceId)
                ? $this->assistants->linkedTeacherOf($user, $workspaceId) ?? 0
                : (int) $user->getKey());
    }
}
