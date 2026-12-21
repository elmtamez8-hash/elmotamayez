<?php

declare(strict_types=1);

namespace App\Modules\LiveSessions\Policies;

use App\Models\User;
use App\Modules\LiveSessions\Models\Attendance;
use App\Modules\Tenancy\Support\Permissions;
use App\Policies\BasePolicy;
use App\Shared\Contracts\AssistantScopeDirectory;
use App\Shared\Support\StaffScope;
use Illuminate\Auth\Access\Response;

/**
 * Who may read and change a mark.
 *
 * Row ownership comes first and needs no permission: a student reads their own
 * attendance because it is theirs. A teacher needs both the permission and the
 * workspace boundary — the permission answers "may this role ever look?", the
 * boundary answers "at this row?" (Constitution I, guardian rule).
 */
class AttendancePolicy extends BasePolicy
{
    public function view(User $user, Attendance $attendance): Response
    {
        if ((int) $attendance->student_user_id === (int) $user->getKey()) {
            return Response::allow();
        }

        if (($workspaceCheck = $this->belongsToCurrentWorkspace($attendance))->denied()) {
            return $workspaceCheck;
        }

        return $user->can(Permissions::ATTENDANCE_VIEW)
            ? Response::allow()
            : Response::deny();
    }

    /**
     * Marking someone present by hand.
     *
     * The edit window is NOT checked here. It is enforced in OverrideAttendance,
     * because it is a business rule about time rather than about identity, and
     * Constitution II puts those in the Action where the panel and the seeders
     * meet them too.
     */
    public function override(User $user, Attendance $attendance): Response
    {
        if (($workspaceCheck = $this->belongsToCurrentWorkspace($attendance))->denied()) {
            return $workspaceCheck;
        }

        if (($scopeCheck = $this->withinAssistantScope($user, $attendance))->denied()) {
            return $scopeCheck;
        }

        return $user->can(Permissions::ATTENDANCE_OVERRIDE)
            ? Response::allow()
            : Response::deny();
    }

    /**
     * Spec 010 · FR-005 — a confined assistant marks the register of their courses.
     *
     * On `override` and not on `view`: reading the register is `ATTENDANCE_VIEW`,
     * which an assistant holds by default and which the teacher grants for the
     * workspace; changing a mark is the act, and an act outside the assistant's
     * ground is what FR-005 refuses. A session with no course is refused for a
     * confined assistant, in the directory, once for all three surfaces.
     *
     * ⚠️ `ATTENDANCE_VIEW` is workspace-wide only for the sessions the assistant
     * may open at all: the register route (`GET /class-sessions/{s}/attendance`)
     * authorises on `ClassSessionPolicy::view()`, which since 2026-09-29 refuses
     * a confined assistant a session outside their courses.
     */
    private function withinAssistantScope(User $user, Attendance $attendance): Response
    {
        $session = $attendance->classSession;
        $courseId = $session?->course_id;
        $calendar = $courseId === null ? $session?->teacherProfile?->user_id : null;

        return app(AssistantScopeDirectory::class)->mayActOnSession(
            $user,
            (int) $attendance->workspace_id,
            $courseId === null ? null : (int) $courseId,
            $calendar === null ? null : (int) $calendar,
        )
            ? Response::allow()
            : StaffScope::rowRefusal();
    }
}
