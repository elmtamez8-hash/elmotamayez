<?php

declare(strict_types=1);

namespace App\Modules\Community\Support;

use Illuminate\Support\Facades\DB;

/** Gives every private thread its teacher: the student's only one, else the owner. */
final class BackfillConversationTeachers
{
    public function __construct(private readonly ThreadTeacher $teachers) {}

    public function __invoke(): int
    {
        $filled = 0;

        DB::table('conversations')
            ->join('workspaces', 'workspaces.id', '=', 'conversations.workspace_id')
            ->where('conversations.kind', 'private')
            ->whereNull('conversations.teacher_user_id')
            ->whereNotNull('conversations.student_user_id')
            ->whereNotNull('workspaces.owner_user_id')
            ->select(['conversations.id', 'conversations.workspace_id', 'conversations.student_user_id', 'workspaces.owner_user_id'])
            ->chunkById(500, function ($threads) use (&$filled): void {
                foreach ($threads as $thread) {
                    $filled += DB::table('conversations')
                        ->where('id', $thread->id)
                        ->whereNull('teacher_user_id')
                        ->update(['teacher_user_id' => $this->teachers->onlyTeacherOf(
                            (int) $thread->workspace_id,
                            (int) $thread->student_user_id,
                        ) ?? (int) $thread->owner_user_id]);
                }
            }, 'conversations.id', 'id');

        return $filled;
    }
}
