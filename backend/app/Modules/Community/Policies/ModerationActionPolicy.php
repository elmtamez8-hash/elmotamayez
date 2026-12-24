<?php

declare(strict_types=1);

namespace App\Modules\Community\Policies;

use App\Models\User;
use App\Modules\Community\Models\AssistantAssignment;
use App\Modules\Community\Models\AssistantScope;
use App\Modules\Community\Support\BanReader;
use App\Modules\Tenancy\Support\Permissions;
use App\Modules\Tenancy\Support\Roles;
use App\Shared\Contracts\AssistantScopeDirectory;
use App\Shared\Support\StaffScope;
use App\Shared\Support\WorkspacePermission;
use Illuminate\Auth\Access\Response;

/**
 * Who may hide a message and ban a participant (`FR-021`).
 *
 * ⚠️ THE TEACHER **AND WHOEVER THEY DELEGATED IT TO**, which is why this is a
 * permission and not an owner check. A rule reading «the teacher alone» would
 * make the one person who cannot watch the room all day the only person who can
 * act in it — and FR-021 says «ومن فُوِّض» in as many words.
 *
 * ⚠️ AND IT IS `chat.moderate`, NOT `chat.reply`. Answering students and silencing
 * them are different powers over the same people; one constant for both would
 * make every assistant who may reply a moderator too, with no way for an owner to
 * separate them. Both live on `$teacher` in `RolePermissionMatrix`, and each is
 * ticked onto a named assistant deliberately.
 *
 * ⚠️ AND THE WORKSPACE IS PASSED IN, never read from the ambient context. The
 * subject's own workspace is what the decision belongs to — a moderator whose
 * context points elsewhere must not act on a room they do not moderate, and
 * `WorkspaceContext::id()` falls back to `users.last_workspace_id` for everybody.
 */
class ModerationActionPolicy
{
    public function __construct(
        private readonly AssistantScopeDirectory $assistants,
        private readonly BanReader $bans,
    ) {}

    public function moderate(User $user, int $workspaceId): Response
    {
        $isMember = $user->workspaces()
            ->withoutGlobalScopes()
            ->whereKey($workspaceId)
            ->exists();

        if (! $isMember) {
            return Response::deny('لا تملك صلاحيّة الإشراف هنا.');
        }

        // Asked of THIS workspace, not the reader's current one (scan F8).
        return WorkspacePermission::holds($user, $workspaceId, Permissions::CHAT_MODERATE)
            ? Response::allow()
            : Response::deny('لا تملك صلاحيّة الإشراف على الشات.');
    }

    /**
     * Banning a PERSON across the workspace, and lifting it (`subject_type = user`).
     *
     * ⛔ SPEC 010 · FR-005 — A CONFINED ASSISTANT BANS ONLY A STUDENT OF THEIR OWN
     * COURSES. The ban has no room to ask about: it silences the person in every
     * thread of the workspace, so until 2026-09-29 an assistant confined to one
     * course could silence a student of any other course (or another member of
     * staff) with `moderate()` alone. `mayActOnStudent()` is the question
     * `teacherSide()` asks of a private thread — «is this person enrolled in a
     * course inside my scope» — and it is the right one here for the same
     * reason: a person names no course.
     *
     * Anyone who is not a student of the scope is refused, which is deliberate:
     * a colleague, a prospect with no enrolment and a student of a far course are
     * the teacher's call. A teacher, an owner and an unconfined assistant pass the
     * scope as a no-op. The lift has its own door, `liftBan()`.
     */
    public function banPerson(User $user, int $workspaceId, int $subjectUserId): Response
    {
        $moderate = $this->moderate($user, $workspaceId);

        if ($moderate->denied()) {
            return $moderate;
        }

        /*
        | ⛔ THE WORKSPACE BAN IS FOR A STUDENT, NEVER FOR STAFF (QA 2026-10-29).
        | `mayActOnStudent()` is TRUE for everybody not confined — it narrows, it
        | never asks «is this a student» — so a teacher member, or an assistant
        | holding `chat.moderate`, banned the OWNER and silenced them in every
        | chat of their own workspace (and could ban themselves). Staff of this
        | workspace are refused by their pivot row; a student or a prospect has
        | no such row. The lift stays open, so a ban placed before this repairs.
        */
        $subject = User::query()->find($subjectUserId);

        if ($subject instanceof User && $subject->workspaces()
            ->wherePivot('workspace_id', $workspaceId)
            ->wherePivot('role', '!=', Roles::STUDENT)
            ->exists()) {
            return Response::deny(self::STAFF_REFUSAL);
        }

        // The newest ban is the whole answer, so a short one over the teacher's would lift it.
        if ($this->assistants->isAssistantIn($user, $workspaceId) && $this->hasScopeRows($user, $workspaceId)) {
            $placedBy = $this->bans->liveBanActorId($subjectUserId, $workspaceId);

            if ($placedBy !== null && $placedBy !== (int) $user->getKey()) {
                return Response::deny('هذا الطالب موقوف بالفعل، ولا يغيّر المنع إلا من وضعه أو المعلّم.');
            }
        }

        // Spec 043, Q4: the workspace ban stays academy-wide — a teacher may ban
        // a prospect who wrote to them, who is enrolled in nothing. Only an
        // assistant is held to their own students.
        return ! $this->assistants->isAssistantIn($user, $workspaceId)
            || $this->assistants->mayActOnStudent($user, $workspaceId, $subjectUserId)
            ? Response::allow()
            : StaffScope::rowRefusal();
    }

    public const STAFF_REFUSAL = 'الإيقاف عن الكتابة للطلاب وحدهم، لا لفريق التدريس.';

    /**
     * Lifting a person's workspace ban (owner decision 2026-09-29).
     *
     * ⚠️ A CONFINED ASSISTANT LIFTS THE BANS THEY PLACED — ALL OF THEM, AND NO
     * OTHERS. Asking `banPerson()` here had two faults: an assistant could undo a
     * ban the teacher placed on a student of their course, and could NOT undo
     * their own ban once that student's enrolment ended (they are then no student
     * of the scope, so `mayActOnStudent()` refuses). Authorship answers both, and
     * it needs no scope question at all. With no live ban there is nothing to
     * undo, and the ban's own door is asked, so a lift never reaches further than
     * a ban. A teacher, an owner and an unconfined assistant lift any ban.
     */
    public function liftBan(User $user, int $workspaceId, int $subjectUserId): Response
    {
        $moderate = $this->moderate($user, $workspaceId);

        if ($moderate->denied()) {
            return $moderate;
        }

        // Spec 043, Q4: workspace bans stay academy-wide, so a TEACHER, the owner
        // and an assistant with no scope rows (unconfined within their teacher)
        // still lift any of them; a CONFINED assistant only their own.
        // No scope rows means «all their teacher's courses» — and also a paused assistant
        // with no teacher, whose courses are none at all.
        if (! $this->assistants->isAssistantIn($user, $workspaceId)
            || (! $this->hasScopeRows($user, $workspaceId) && $this->assistants->scopedCourseIdsFor($user, $workspaceId) !== [])) {
            return Response::allow();
        }

        $placedBy = $this->bans->liveBanActorId($subjectUserId, $workspaceId);

        if ($placedBy === null) {
            return $this->banPerson($user, $workspaceId, $subjectUserId);
        }

        return $placedBy === (int) $user->getKey()
            ? Response::allow()
            : Response::deny('لا يرفع هذا المنع إلا من وضعه أو المعلّم.');
    }

    /** Whether a live assignment here carries scope rows (a CONFINED assistant). */
    private function hasScopeRows(User $user, int $workspaceId): bool
    {
        return AssistantScope::query()
            ->whereIn('assistant_assignment_id', AssistantAssignment::query()
                ->withoutWorkspaceScope()
                ->where('workspace_id', $workspaceId)
                ->where('assistant_user_id', $user->getKey())
                ->active()
                ->select('id'))
            ->exists();
    }
}
