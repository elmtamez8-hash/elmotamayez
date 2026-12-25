<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Assessments\Models\Exam;
use App\Modules\Community\Actions\RevokeAssistant;
use App\Modules\Community\Models\AssistantAssignment;
use App\Modules\Identity\Support\PlatformRole;
use App\Modules\Tenancy\Actions\InviteMember;
use App\Modules\Tenancy\Actions\RemoveMember;
use App\Modules\Tenancy\Actions\UpdateWorkspaceMemberRole;
use App\Modules\Tenancy\Models\Invitation;
use App\Modules\Tenancy\Support\Permissions;
use App\Modules\Tenancy\Support\Roles;
use App\Shared\Support\WorkspaceContext;
use Laravel\Sanctum\Sanctum;

/*
| An invitation is good for one join, by the person it names, while whoever sent
| it may still send it — and leaving a team ends everything (2026-12-24).
*/

beforeEach(function (): void {
    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();

    $this->invite = fn (User $to, string $role, ?User $by = null): Invitation => app(InviteMember::class)
        ->handle($this->workspace, $to->email, $role, $by ?? $this->owner, (string) $this->owner->uuid);

    $this->accept = function (User $user, Invitation $invitation) {
        Sanctum::actingAs($user);

        return $this->postJson("/api/v1/workspaces/invitations/{$invitation->plainToken}/accept");
    };

    $this->roleOf = fn (User $user): ?string => $this->workspace->members()
        ->where('user_id', $user->getKey())->first()?->getRelationValue('pivot')?->getAttribute('role');
});

it('never turns an acceptance into a role change', function (): void {
    $person = User::factory()->create(['platform_role' => PlatformRole::Teacher]);
    $invitation = ($this->invite)($person, Roles::TEACHER);
    $this->addWorkspaceMember($this->workspace, Roles::STUDENT, $person);

    ($this->accept)($person, $invitation)->assertUnprocessable();

    $teaches = app(WorkspaceContext::class)->forWorkspace(
        $this->workspace,
        fn (): bool => $person->fresh()->can(Permissions::COURSES_UPDATE),
    );
    expect($teaches)->toBeFalse()->and(($this->roleOf)($person))->toBe(Roles::STUDENT);

    // And the inviter is told at once, since they can see the member already.
    expect(fn () => ($this->invite)($person, Roles::TEACHER))->toThrow(DomainException::class);
});

it('keeps only the newest invitation to one address', function (): void {
    $person = User::factory()->create(['platform_role' => PlatformRole::Teacher]);
    $wide = ($this->invite)($person, Roles::TENANT_OWNER);
    $narrow = ($this->invite)($person, Roles::ASSISTANT_TEACHER);

    ($this->accept)($person, $wide)->assertNotFound();
    ($this->accept)($person, $narrow)->assertOk();
    expect(($this->roleOf)($person))->toBe(Roles::ASSISTANT_TEACHER);
});

it('voids what a removed or withdrawn person was still holding', function (string $door): void {
    $person = User::factory()->create(['platform_role' => PlatformRole::Teacher]);
    $second = ($this->invite)($person, Roles::ASSISTANT_TEACHER);
    $this->addWorkspaceMember($this->workspace, Roles::ASSISTANT_TEACHER, $person);
    $person->forceFill(['last_workspace_id' => $this->workspace->getKey()])->save();

    if ($door === 'removed') {
        app(RemoveMember::class)->handle($this->workspace, $person);
    } else {
        app(RevokeAssistant::class)->handle(AssistantAssignment::factory()->create([
            'workspace_id' => $this->workspace->getKey(),
            'assistant_user_id' => $person->getKey(),
        ]));
    }

    ($this->accept)($person, $second)->assertNotFound();
    expect(($this->roleOf)($person))->toBeNull()
        ->and($person->refresh()->last_workspace_id)->toBeNull();
})->with(['removed', 'withdrawn']);

it('refuses an invitation whose sender may no longer send it', function (string $fate): void {
    $sender = $this->addWorkspaceMember($this->workspace, Roles::TENANT_OWNER);
    $friend = User::factory()->create(['platform_role' => PlatformRole::Teacher]);
    $invitation = ($this->invite)($friend, Roles::ASSISTANT_TEACHER, $sender);

    if ($fate === 'removed') {
        app(RemoveMember::class)->handle($this->workspace, $sender);
    } else {
        app(UpdateWorkspaceMemberRole::class)->handle($this->workspace, $sender, Roles::ASSISTANT_TEACHER, $this->owner);
    }

    ($this->accept)($friend, $invitation)->assertUnprocessable();
    expect(($this->roleOf)($friend))->toBeNull();
})->with(['removed', 'demoted']);

it('asks a staff invitee to confirm their address first', function (): void {
    $person = User::factory()->unverified()->create(['platform_role' => PlatformRole::Teacher]);
    $invitation = ($this->invite)($person, Roles::ASSISTANT_TEACHER);

    ($this->accept)($person, $invitation)->assertUnprocessable();
    expect(($this->roleOf)($person))->toBeNull();

    $person->markEmailAsVerified();
    ($this->accept)($person, $invitation)->assertOk();
});

it('closes the course-less papers to somebody who left, and keeps them for a member', function (): void {
    $person = $this->addWorkspaceMember($this->workspace, Roles::STUDENT);
    $exam = app(WorkspaceContext::class)->forWorkspace($this->workspace, fn (): Exam => Exam::factory()->published()->create([
        'workspace_id' => $this->workspace->getKey(),
        'course_id' => null,
    ]));

    $this->setCurrentWorkspace($this->workspace, $person);
    Sanctum::actingAs($person);
    $listed = fn (): array => collect($this->getJson('/api/v1/exams')->assertOk()->json('data'))->pluck('uuid')->all();

    expect($listed())->toBe([(string) $exam->uuid]);
    $this->getJson("/api/v1/exams/{$exam->uuid}")->assertOk();

    // The context is left standing on purpose: a live session key does exactly that.
    $this->workspace->members()->detach($person->getKey());

    expect($listed())->toBe([]);
    $this->postJson("/api/v1/exams/{$exam->uuid}/attempts")->assertForbidden();
});
