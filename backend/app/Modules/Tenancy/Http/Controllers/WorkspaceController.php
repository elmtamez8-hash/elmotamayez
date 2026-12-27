<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Tenancy\Actions\AcceptInvitation;
use App\Modules\Tenancy\Actions\CreateWorkspace;
use App\Modules\Tenancy\Actions\InviteMember;
use App\Modules\Tenancy\Actions\RemoveMember;
use App\Modules\Tenancy\Actions\SwitchWorkspace;
use App\Modules\Tenancy\Actions\UpdateWorkspace;
use App\Modules\Tenancy\Actions\UpdateWorkspaceMemberRole;
use App\Modules\Tenancy\DTOs\CreateWorkspaceDTO;
use App\Modules\Tenancy\Http\Requests\CreateWorkspaceRequest;
use App\Modules\Tenancy\Http\Requests\InviteMemberRequest;
use App\Modules\Tenancy\Http\Requests\UpdateMemberRoleRequest;
use App\Modules\Tenancy\Http\Requests\UpdateWorkspaceRequest;
use App\Modules\Tenancy\Http\Resources\WorkspaceResource;
use App\Modules\Tenancy\Models\Invitation;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Support\InvitationMailer;
use App\Modules\Tenancy\Support\Permissions;
use App\Modules\Tenancy\Support\RoleLabels;
use App\Modules\Tenancy\Support\Roles;
use App\Modules\Tenancy\Support\TeachingMembers;
use App\Shared\Contracts\AssistantScopeDirectory;
use App\Shared\Contracts\EnrollmentDirectory;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WorkspaceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $workspaces = $this->currentUser($request)->workspaces()->withPivot('role')->get();

        return response()->json(WorkspaceResource::collection($workspaces));
    }

    public function store(CreateWorkspaceRequest $request, CreateWorkspace $action): JsonResponse
    {
        $workspace = $action->handle(CreateWorkspaceDTO::fromArray($request->validated()), $this->currentUser($request));

        return response()->json(WorkspaceResource::make($workspace), 201);
    }

    public function switch(Request $request, Workspace $workspace, SwitchWorkspace $action): JsonResponse
    {
        $this->authorize('view', $workspace);

        $action->handle($workspace);

        return response()->json(WorkspaceResource::make($workspace->fresh()));
    }

    public function members(
        Request $request,
        Workspace $workspace,
        AssistantScopeDirectory $assistants,
        EnrollmentDirectory $enrollments,
    ): JsonResponse {
        // `members.view`, not mere membership: a student is a member too, and
        // this list carries every member's email (see WorkspacePolicy::viewMembers).
        $this->authorize('viewMembers', $workspace);

        /*
        | ⚠️ AND A CONFINED ASSISTANT READS THE STAFF AND THEIR OWN STUDENTS ONLY
        | (spec 010 · FR-005, audit 2026-09-30). `members.view` is on the
        | assistant role by default, and the student rows here carry an EMAIL:
        | an assistant confined to one course read every student of every course.
        | Filtered IN THE QUERY, never after the page is read, so `total` and
        | `last_page` count what the reader may see. The student set is
        | `activeStudentIdsFor()` over the scope — the same GRANTING statuses
        | `mayActOnStudent()` reads, so the list and the per-student doors agree.
        | «Staff» is every role but `student`, as `StaffAccounts` spells it.
        */
        $workspaceId = (int) $workspace->getKey();
        $scoped = $assistants->scopedCourseIdsFor($this->currentUser($request), $workspaceId);
        $studentIds = [];

        foreach ($scoped ?? [] as $courseId) {
            array_push($studentIds, ...$enrollments->activeStudentIdsFor($workspaceId, $courseId));
        }

        $studentIds = array_values(array_unique($studentIds));

        /*
        | ⚠️ PAGED, BECAUSE `workspace_members` CARRIES THE STUDENTS TOO. A
        | teacher's team is three people and their workspace is three people plus
        | every student they ever added — so the unpaged read loaded the whole
        | roll, hydrated, on every visit to «فريقك». Ordered by id so a page is
        | the same rows twice: MySQL guarantees no order without one, and an
        | unordered page two can repeat a row of page one and skip another.
        */
        $page = $workspace->members()
            ->withPivot('role')
            ->when($scoped !== null, fn ($query) => $query->where(
                fn ($visible) => $visible
                    ->where('workspace_members.role', '!=', Roles::STUDENT)
                    ->orWhereIn('users.id', $studentIds),
            ))
            ->orderBy('users.id')
            ->paginate(50);

        return response()->json([
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                // For «which teacher will the assistant work with?», asked by whoever invites.
                'teachers' => $this->currentUser($request)->can(Permissions::MEMBERS_INVITE) ? TeachingMembers::options($workspaceId) : [],
            ],
            'data' => $page->getCollection()->map(fn (User $member) => [
                'uuid' => $member->uuid,
                'name' => $member->name,
                'email' => $member->email,
                'role' => $member->getRelationValue('pivot')?->getAttribute('role'),
                // The Arabic comes from the server, where the role names live.
                // A map in the browser had already drifted from `Roles.php` and
                // was printing five of the seven as English slugs.
                'role_label' => RoleLabels::for($member->getRelationValue('pivot')?->getAttribute('role')),
                /*
                | ⚠️ ANSWERED HERE RATHER THAN DERIVED IN THE BROWSER. The owner
                | is the one row whose role may not change, and the refusal lives
                | in `UpdateWorkspaceMemberRole`; a screen that re-derived it from
                | some other field would be a second spelling of one rule, and the
                | direction it fails in is a control offered for an act the server
                | refuses.
                */
                'is_owner' => $workspace->isOwnedBy($member),
            ]),
        ]);
    }

    public function invite(InviteMemberRequest $request, Workspace $workspace, InviteMember $action): JsonResponse
    {
        $this->authorize('manageMembers', $workspace);

        $invitation = $action->handle($workspace, $request->validated('email'), $request->validated('role'), $this->currentUser($request), $request->validated('teacher'));

        return response()->json([
            'token' => $invitation->plainToken,
            'email_sent' => InvitationMailer::send($workspace, $invitation),
        ], 201);
    }

    public function update(UpdateWorkspaceRequest $request, Workspace $workspace, UpdateWorkspace $action): JsonResponse
    {
        return response()->json(WorkspaceResource::make($action->handle($workspace, $request->validated())));
    }

    /**
     * Change what a member of this workspace may do (`members.update`).
     *
     * ⚠️ ITS FIRST HTTP SURFACE. The permission has existed since the module did;
     * until now the only way to change somebody's role was to remove them and
     * invite them again, which loses their membership record and mails them an
     * invitation to a job they already hold.
     */
    public function updateMemberRole(
        UpdateMemberRoleRequest $request,
        Workspace $workspace,
        User $member,
        UpdateWorkspaceMemberRole $action,
    ): JsonResponse {
        $this->authorize('updateMembers', $workspace);

        try {
            $action->handle($workspace, $member, (string) $request->validated('role'), $this->currentUser($request));
        } catch (DomainException $e) {
            // The owner's own row, a uuid belonging to nobody in this team, your
            // own row, and a role above your own (`RoleGrants`). All refusals
            // carrying a sentence, never a 500.
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(null, 204);
    }

    public function removeMember(Request $request, Workspace $workspace, User $member, RemoveMember $action): JsonResponse
    {
        $this->authorize('removeMember', $workspace);

        if ($workspace->isOwnedBy($member)) {
            return response()->json(['message' => 'لا يمكن إزالة مالك الأكاديمية.'], 422);
        }

        $action->handle($workspace, $member);

        return response()->json(null, 204);
    }

    /**
     * Public lookup so the invitee can see what they were invited to before
     * signing in. The token is the secret; nothing else identifying is exposed.
     */
    public function showInvitation(string $token): JsonResponse
    {
        $invitation = $this->findInvitation($token);

        return response()->json([
            'workspace_name' => $invitation->workspace->name,
            'email' => $invitation->email,
            'role' => $invitation->role,
            'role_label' => RoleLabels::for($invitation->role),
            'expires_at' => $invitation->expires_at,
            'is_expired' => $invitation->isExpired(),
            'is_accepted' => $invitation->isAccepted(),
        ]);
    }

    public function acceptInvitation(Request $request, string $token, AcceptInvitation $action): JsonResponse
    {
        $workspace = $action->handle($this->findInvitation($token), $this->currentUser($request));

        return response()->json(WorkspaceResource::make($workspace));
    }

    /**
     * The invitee is not a member of the workspace yet, so their current
     * workspace must not filter this lookup — the single-use token authorizes it.
     */
    private function findInvitation(string $token): Invitation
    {
        return Invitation::query()
            ->withoutWorkspaceScope()
            ->with('workspace')
            ->where('token', Invitation::hashToken($token))
            ->firstOrFail();
    }
}
