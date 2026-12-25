<?php

declare(strict_types=1);

namespace App\Modules\Community\Actions;

use App\Modules\Community\Models\AssistantAssignment;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Support\TeachingMembers;
use App\Shared\Actions\Action;
use App\Shared\Contracts\AssistantScopeDirectory;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The owner hands an assistant to another teacher (spec 043, US4).
 *
 * ⛔ The course limits go with the old teacher: kept, they would confine the
 * assistant to courses the new link no longer reaches, i.e. to nothing.
 */
class MoveAssistantToTeacher extends Action
{
    public function __construct(private readonly AssistantScopeDirectory $directory) {}

    public function handle(AssistantAssignment $assignment, string $teacherUuid): AssistantAssignment
    {
        $workspaceId = (int) $assignment->workspace_id;
        $teacher = TeachingMembers::query($workspaceId)->where('uuid', $teacherUuid)->value('id');

        if ($teacher === null) {
            throw ValidationException::withMessages(['teacher' => 'هذا المدرّس ليس ضمن فريقك. حدّث الصفحة واختر من جديد.']);
        }

        DB::transaction(function () use ($assignment, $workspaceId, $teacher): void {
            $row = AssistantAssignment::query()->withoutWorkspaceScope()->whereKey($assignment->getKey())->lockForUpdate()->firstOrFail();

            if ($row->revoked_at !== null || ! WorkspaceMember::query()
                ->where('workspace_id', $workspaceId)
                ->where('user_id', $row->assistant_user_id)
                ->exists()) {
                throw ValidationException::withMessages(['teacher' => 'انتهت مهمّة هذا المساعد، فلا يُنقل. ادعُه إلى الفريق من جديد أولاً.']);
            }

            if ((int) $row->teacher_user_id === (int) $teacher) {
                return;
            }

            $row->scopes()->delete();
            $row->forceFill(['teacher_user_id' => (int) $teacher])->save();
        });

        $this->directory->forgetWorkspace($workspaceId);

        return $assignment->refresh();
    }
}
