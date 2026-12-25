<?php

declare(strict_types=1);

namespace App\Modules\Community\Support;

use Illuminate\Support\Facades\DB;
use stdClass;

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
                    $filled += $this->place($thread);
                }
            }, 'conversations.id', 'id');

        return $filled;
    }

    /**
     * Under the student's one teacher, else the owner. A thread written while a
     * release was landing may find its place taken: it goes to the owner's, and
     * when that is taken too its messages join it. The emptied row stays, unlisted.
     */
    private function place(stdClass $thread): int
    {
        $owner = (int) $thread->owner_user_id;
        $teacher = $this->teachers->onlyTeacherOf((int) $thread->workspace_id, (int) $thread->student_user_id) ?? $owner;

        return DB::transaction(function () use ($thread, $owner, $teacher): int {
            foreach (array_unique([$teacher, $owner]) as $candidate) {
                if ($this->taken($thread, $candidate) === null) {
                    return DB::table('conversations')->where('id', $thread->id)
                        ->whereNull('teacher_user_id')->update(['teacher_user_id' => $candidate]);
                }
            }

            $into = $this->taken($thread, $owner);
            $moved = DB::table('messages')->where('conversation_id', $thread->id)->update(['conversation_id' => $into]);

            if ($moved > 0) {
                DB::table('conversations')->where('id', $into)
                    ->update(['last_message_id' => DB::table('messages')->where('conversation_id', $into)->max('id')]);
                DB::table('conversations')->where('id', $thread->id)->update(['last_message_id' => null]);
            }

            return $moved > 0 ? 1 : 0;
        });
    }

    private function taken(stdClass $thread, int $teacher): ?int
    {
        $id = DB::table('conversations')
            ->where('workspace_id', $thread->workspace_id)
            ->where('student_user_id', $thread->student_user_id)
            ->where('teacher_user_id', $teacher)
            ->value('id');

        return $id === null ? null : (int) $id;
    }
}
