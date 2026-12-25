<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Actions;

use App\Models\User;
use App\Modules\Identity\Support\TwoFactorMandate;
use App\Modules\Tenancy\Events\WorkspaceMemberAdded;
use App\Modules\Tenancy\Models\Invitation;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Support\RoleGrants;
use App\Modules\Tenancy\Support\Roles;
use App\Modules\Tenancy\Support\StaffAccounts;
use App\Shared\Actions\Action;
use App\Shared\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class AcceptInvitation extends Action
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly RoleGrants $grants,
    ) {}

    public function handle(Invitation $invitation, User $user): Workspace
    {
        if ($invitation->isAccepted()) {
            throw new \DomainException('This invitation has already been accepted.');
        }

        if ($invitation->isExpired()) {
            throw new \DomainException('This invitation has expired.');
        }

        // The invitation names its invitee: a forwarded token must not let a
        // different account into the workspace.
        if (! hash_equals(mb_strtolower($invitation->email), mb_strtolower($user->email))) {
            throw new \DomainException("This invitation was sent to {$invitation->email}. Sign in with that address to accept it.");
        }

        /*
        | ⛔ The invitation may predate the rule, or name an address that
        | registered as a student after it was sent — so the refusal is asked
        | again at the door that actually writes the row (owner decision
        | 2026-09-26, {@see StaffAccounts}).
        */
        StaffAccounts::guard($user, $invitation->role);

        /*
        | ⛔ `users.email` IS TYPED, NOT PROVED, UNTIL IT IS CONFIRMED (2026-12-24).
        | The link travels by hand and shows the invited address, so whoever read
        | it could register that address with their own password and join the
        | staff. A student's invitation opens no one else's records.
        */
        if ($invitation->role !== Roles::STUDENT && ! $user->hasVerifiedEmail()) {
            throw new \DomainException('أكّد بريدك الإلكتروني أولاً من الرسالة التي وصلتك، ثم اقبل الدعوة.');
        }

        $workspace = $invitation->workspace;

        $this->guardInviter($invitation, $workspace);

        /*
        | ⛔ AN ACCEPTANCE IS A JOIN, NEVER A ROLE CHANGE (2026-12-24). It left an
        | existing member's `student` row as it was and added the teacher role
        | beside it — a teacher to `can()`, a learner to every course-scope check,
        | so confined to nothing. `UpdateWorkspaceMemberRole` moves both halves.
        */
        if ($workspace->members()->where('user_id', $user->getKey())->exists()) {
            throw new \DomainException('أنت ضمن هذا الفريق بالفعل. لتغيير دورك اطلب ذلك من صاحب الفريق.');
        }

        return DB::transaction(function () use ($invitation, $user, $workspace): Workspace {
            $workspace->members()->attach($user->getKey(), [
                'role' => $invitation->role,
                'joined_at' => now(),
            ]);

            $invitation->update([
                'accepted_at' => now(),
                'accepted_by' => $user->getKey(),
            ]);

            // Assign the spatie role within this workspace's team context.
            $this->context->set($workspace);
            $user->assignRole($invitation->role);

            // Joining as a teacher or an assistant grants access to other
            // people's payments and records; joining as a student does not.
            if (TwoFactorMandate::isPrivileged($invitation->role)) {
                TwoFactorMandate::applyTo($user);
            }

            event(new WorkspaceMemberAdded(
                $workspace,
                $user,
                $invitation->role,
                $invitation->teacher_user_id === null ? null : (int) $invitation->teacher_user_id,
            ));

            return $workspace;
        });
    }

    /**
     * Whoever sent it must still be able to send it: a removed or demoted member
     * could otherwise come back through an address they had invited beforehand.
     *
     * A null `invited_by` is a row from before the column (gone in seven days).
     */
    private function guardInviter(Invitation $invitation, Workspace $workspace): void
    {
        if ($invitation->invited_by === null) {
            return;
        }

        $inviter = $invitation->inviter;

        $mayInvite = $inviter !== null && $this->context->forWorkspace($workspace, function () use ($inviter, $workspace): bool {
            $inviter->unsetRelation('roles')->unsetRelation('permissions');

            return Gate::forUser($inviter)->allows('manageMembers', $workspace);
        });

        if (! $mayInvite) {
            throw new \DomainException('هذه الدعوة لم تعد سارية. اطلب من صاحب الفريق دعوة جديدة.');
        }

        $this->grants->guard($workspace, $inviter, null, $invitation->role);
    }
}
