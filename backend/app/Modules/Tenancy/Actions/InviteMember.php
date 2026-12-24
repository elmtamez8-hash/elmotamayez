<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Actions;

use App\Models\User;
use App\Modules\Tenancy\Models\Invitation;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Support\RoleGrants;
use App\Modules\Tenancy\Support\StaffAccounts;
use App\Shared\Actions\Action;
use DomainException;
use Illuminate\Support\Str;

class InviteMember extends Action
{
    public function __construct(private readonly RoleGrants $grants) {}

    /**
     * ⚠️ `$inviter` IS REQUIRED (audit 2026-09-30). It was nullable and read by
     * nothing; a guard that skips a null actor is the hole it was meant to close.
     */
    public function handle(Workspace $workspace, string $email, string $role, User $inviter): Invitation
    {
        $account = StaffAccounts::accountFor($email);

        /*
        | ⛔ حسابُ الطالبِ أو وليِّ الأمرِ لا يصيرُ عضواً في الفريق (قرارُ المالك
        | 2026-09-26) — والرفضُ هنا لمن هو عضوٌ في هذه المساحةِ أصلاً وحدَه.
        |
        | A stranger's address is NOT refused here (2026-12-24): the refusal told
        | any self-registered teacher which addresses belong to students and
        | parents. `AcceptInvitation` asks the same guard, where only the owner of
        | the address reads the answer — {@see StaffAccounts}.
        */
        if ($account !== null && $workspace->members()->where('user_id', $account->getKey())->exists()) {
            StaffAccounts::guard($account, $role);

            // A second invitation is not a role change: accepting it wrote the new
            // role beside the old membership row, and the two disagreed.
            throw new DomainException('هذا الشخص ضمن فريقك بالفعل. غيّر دوره من قائمة الفريق.');
        }

        /*
        | ⛔ A delegated `members.invite` invites no `tenant-owner` and no role
        | above its own, and nobody re-invites themselves into a new role
        | ({@see RoleGrants}).
        */
        $this->grants->guard($workspace, $inviter, $account, $role);

        // The newest invitation is the only live one: a wider role sent first by
        // mistake must not stay redeemable behind its correction.
        Invitation::voidPending((int) $workspace->getKey(), $email);

        $plain = Str::random(64);

        $invitation = Invitation::create([
            'workspace_id' => $workspace->getKey(),
            'email' => $email,
            'role' => $role,
            'token' => Invitation::hashToken($plain),
            'expires_at' => now()->addDays(7),
            'invited_by' => $inviter->getKey(),
        ]);

        // The one moment the plain value exists — see `Invitation::$plainToken`.
        $invitation->plainToken = $plain;

        return $invitation;
    }
}
