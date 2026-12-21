<?php

declare(strict_types=1);

namespace App\Modules\Courses\Listeners;

use App\Modules\Tenancy\Events\WorkspaceMemberRemoved;
use App\Modules\Tenancy\Events\WorkspaceMemberRoleChanged;
use App\Modules\Tenancy\Support\Roles;
use App\Shared\Contracts\AssistantScopeDirectory;
use Illuminate\Support\Facades\DB;

/**
 * Spec 043, R9 — a teacher who leaves or stops teaching hands their courses to
 * «بلا مدرس» (the owner places them) and their assistants are paused.
 *
 * Synchronous, inside the caller's transaction: the stored teacher and the
 * membership must never disagree, or the departed person keeps a scope.
 *
 * ⚠️ THE FIRST STATEMENT LOCKS THE MEMBER ROW — the same lock `CreateCourse`
 * takes before it reads the role — so a course created during a demotion is
 * either created first and handed over here, or created after with the new role.
 *
 * Conversations are left alone: the owner reads them, and the student's side
 * already closes for writing (community gotchas). `DB::table`, so soft-deleted
 * courses are handed over too — a restore must not bring the leaver back.
 */
final class HandOverLeaversCourses
{
    private const TEACHING = [Roles::TEACHER, Roles::TENANT_OWNER];

    public function __construct(private readonly AssistantScopeDirectory $scope) {}

    public function handle(WorkspaceMemberRemoved|WorkspaceMemberRoleChanged $event): void
    {
        if ($event instanceof WorkspaceMemberRoleChanged
            && (! in_array($event->fromRole, self::TEACHING, true) || in_array($event->toRole, self::TEACHING, true))) {
            return;
        }

        $workspaceId = (int) $event->workspace->getKey();
        $userId = (int) $event->user->getKey();

        DB::table('workspace_members')
            ->where('workspace_id', $workspaceId)
            ->where('user_id', $userId)
            ->update(['id' => DB::raw('id')]);

        DB::table('courses')
            ->where('workspace_id', $workspaceId)
            ->where('teacher_user_id', $userId)
            ->update(['teacher_user_id' => null]);

        DB::table('assistant_assignments')
            ->where('workspace_id', $workspaceId)
            ->where('teacher_user_id', $userId)
            ->update(['teacher_user_id' => null]);

        $this->scope->forgetWorkspace($workspaceId);
    }
}
