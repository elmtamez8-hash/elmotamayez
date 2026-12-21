<?php

declare(strict_types=1);

namespace App\Modules\LiveSessions\Support;

use App\Models\User;
use App\Modules\Marketplace\Models\TeacherProfile;
use App\Modules\Tenancy\Models\Workspace;
use App\Shared\Contracts\AssistantScopeDirectory;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Whose calendar a person may write to.
 *
 * ⚠️ NOTHING ASKED THIS QUESTION UNTIL NOW, AND `sessions.manage` SITS ON THE
 * TEACHER ROLE. `ClassSessionPolicy::create(User $user)` receives the class and
 * never the profile, so it can only ask «may you schedule at all»; the named
 * `teacher_profile_uuid` was then carried from the request into
 * `ClassSession::create()` with `$actor` used for `created_by` and nothing else.
 * The one check on it — `WorkspaceRules::exists` — is satisfied by any colleague
 * BY DEFINITION, so a teacher in a shared academy could put a lesson on another
 * teacher's calendar. `created_by` records who did it; no guard prevented it.
 *
 * And it is not a display concern: since spec 014 the teacher is paid FROM
 * DELIVERY, so a session on someone's calendar becomes their teaching unit and
 * their ledger entry the moment it is taught.
 *
 * ⚠️ THE PREDICATE IS A COLUMN, NEVER A ROLE NAME. `Workspace::isOwnedBy()` is
 * the durable fact; a rule written against `tenant-owner` is one rename away from
 * guarding nothing — the lesson `AssistantScopeDirectory` already wrote down.
 *
 * ⚠️ AND NO NEW PERMISSION. A tenant permission has to be added to the role
 * arrays AND backfilled into every workspace that already has its roles seeded —
 * the runtime-catalogue family this repository has been bitten by five times. The
 * owner column answers it today, for every workspace, with nothing to seed.
 *
 * The cross-workspace case is already closed upstream: `WorkspaceRules::exists`
 * refuses a profile outside the caller's workspace before this is ever reached.
 * What is left is the within-workspace case, which is the whole defect.
 */
class SchedulableTeachers
{
    public function __construct(private readonly AssistantScopeDirectory $assistants) {}

    /**
     * Who answers a student's private-hour request on this calendar: the
     * calendar's teacher, the academy's owner, or one of the academy's
     * assistants — never a COLLEAGUE teacher (owner decision 2026-12-21).
     *
     * ⚠️ ONE RULE FOR «قبول» AND «رفض». Until 2026-12-21 the accept asked
     * `assert()` and the reject asked nothing past `sessions.manage`, which the
     * teacher role holds — so any teacher in a shared academy could refuse a
     * colleague's student, and the assistant who holds the permission could
     * refuse but never accept. The assistant's course scope is not asked here:
     * `PrivateSessionRequestPolicy::decide()` asks it, beside the permission.
     */
    public function mayDecideRequestOn(User $actor, TeacherProfile $profile): bool
    {
        return $this->mayScheduleFor($actor, $profile)
            || $this->assistants->isAssistantIn($actor, (int) $profile->workspace_id);
    }

    /**
     * `mayDecideRequestOn()` for a whole queue: `null` is «every row» (the owner,
     * or an assistant — whose queue is already narrowed to their courses),
     * otherwise the actor's own profile ids.
     *
     * @return list<int>|null
     */
    public function decidableProfileIdsFor(User $actor, int $workspaceId): ?array
    {
        return $this->assistants->isAssistantIn($actor, $workspaceId)
            ? null
            : $this->profileIdsFor($actor, $workspaceId);
    }

    /**
     * The profile a scheduler is writing to unless they say otherwise.
     *
     * ⚠️ THE DEFAULT IS THE ANSWER, NOT A CONVENIENCE. This product is one
     * independent teacher per workspace — not an academy with staff underneath —
     * so asking a teacher to identify themselves from a list is a question with
     * one possible answer, and the screen that asked it left its own create
     * button dead until the operator noticed a picker in a different card.
     *
     * `Settlement`'s `ResolvesOwnTeacher` reached the same conclusion from the
     * read side and takes no `teacher` parameter at all; this is the write side
     * of it. Matching on `user_id` is what makes the answer the caller's own by
     * construction — «the teacher in this workspace» would hand back whichever
     * row came first the day a second one exists.
     */
    public function ownProfile(User $actor): ?TeacherProfile
    {
        return TeacherProfile::query()
            ->withoutGlobalScopes()
            ->where('user_id', $actor->getKey())
            ->first();
    }

    /**
     * Your own profile, or anyone's if you own the academy.
     */
    public function mayScheduleFor(User $actor, TeacherProfile $profile): bool
    {
        if ($profile->user_id === $actor->getKey()) {
            return true;
        }

        $workspace = Workspace::query()
            ->withoutGlobalScopes()
            ->find($profile->workspace_id);

        return $workspace instanceof Workspace && $workspace->isOwnedBy($actor);
    }

    /**
     * `mayScheduleFor()` for a whole list, in two queries: `null` is «every
     * profile» (the academy's owner), otherwise the profile ids that are the
     * actor's own. The queue stamps each row with it, so a colleague's request
     * no longer offers a «قبول» that `assert()` then refuses (journey audit
     * 2026-10-21).
     *
     * @return list<int>|null
     */
    public function profileIdsFor(User $actor, int $workspaceId): ?array
    {
        $workspace = Workspace::query()->withoutGlobalScopes()->find($workspaceId);

        if ($workspace instanceof Workspace && $workspace->isOwnedBy($actor)) {
            return null;
        }

        return array_values(array_map(
            static fn ($id): int => (int) $id,
            TeacherProfile::query()->withoutGlobalScopes()->where('user_id', $actor->getKey())->pluck('id')->all(),
        ));
    }

    /**
     * ⚠️ RAISED IN THE ACTION, NOT IN THE FORM REQUEST. The Action is the entry
     * point seeders, Filament and the API share (Constitution II); a guard in the
     * request shapes one HTTP call and nothing else.
     *
     * @throws AuthorizationException
     */
    public function assert(User $actor, TeacherProfile $profile): void
    {
        if ($this->mayScheduleFor($actor, $profile)) {
            return;
        }

        // Named, not uniform: this is not an entitlement question whose shape
        // leaks something (FR-015's family) — it is an operator being told they
        // picked the wrong person, and the fix is to pick themselves.
        throw new AuthorizationException('لا يمكنك جدولة حصة على تقويم مدرّس آخر.');
    }
}
