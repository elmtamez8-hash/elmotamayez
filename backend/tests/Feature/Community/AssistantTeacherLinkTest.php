<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Community\Models\AssistantAssignment;
use App\Modules\Tenancy\Actions\AcceptInvitation;
use App\Modules\Tenancy\Models\Invitation;
use App\Modules\Tenancy\Support\Roles;
use Laravel\Sanctum\Sanctum;

/*
| Spec 043 · US4 — an assistant works for one teacher: named on the invitation,
| changed by the owner, and the access flips with it.
*/

beforeEach(function (): void {
    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($this->workspace, $this->owner);
    [$this->a, $this->courseA] = $this->addTeacher($this->workspace);
    [$this->b, $this->courseB] = $this->addTeacher($this->workspace);

    $this->as = function (User $reader): void {
        app()->forgetScopedInstances();
        Sanctum::actingAs($reader);
        $this->setCurrentWorkspace($this->workspace, $reader);
    };

    $this->invite = fn (string $email, array $extra = []) => $this->postJson(
        "/api/v1/workspaces/{$this->workspace->uuid}/invitations",
        ['email' => $email, 'role' => Roles::ASSISTANT_TEACHER, ...$extra],
    );

    $this->join = function (User $teacher): AssistantAssignment {
        $assistant = User::factory()->create();
        ($this->as)($this->owner);
        ($this->invite)($assistant->email, ['teacher' => (string) $teacher->uuid])->assertCreated();
        app(AcceptInvitation::class)->handle(Invitation::query()->where('email', $assistant->email)->sole(), $assistant);

        return AssistantAssignment::query()->withoutWorkspaceScope()->where('assistant_user_id', $assistant->getKey())->sole();
    };
});

it('asks which teacher only where several teach, and only among them', function (): void {
    ($this->as)($this->owner);
    ($this->invite)('one@example.test')->assertUnprocessable()->assertJsonValidationErrors('teacher');
    ($this->invite)('one@example.test', ['teacher' => (string) User::factory()->create()->uuid])
        ->assertUnprocessable()->assertJsonValidationErrors('teacher');

    [$solo, $soloOwner] = $this->createWorkspaceWithOwner();
    app()->forgetScopedInstances();
    Sanctum::actingAs($soloOwner);
    $this->setCurrentWorkspace($solo, $soloOwner);
    $this->postJson("/api/v1/workspaces/{$solo->uuid}/invitations", ['email' => 'two@example.test', 'role' => Roles::ASSISTANT_TEACHER])
        ->assertCreated();
});

it('links the assistant to the teacher named, and moves them with their access', function (): void {
    $assignment = ($this->join)($this->a);
    $assistant = $assignment->assistant;
    expect((int) $assignment->teacher_user_id)->toBe((int) $this->a->getKey());

    ($this->as)($assistant);
    $this->getJson("/api/v1/courses/{$this->courseA->uuid}/tree")->assertOk();
    $this->getJson("/api/v1/courses/{$this->courseB->uuid}/tree")->assertNotFound();

    ($this->as)($this->owner);
    $scope = "/api/v1/manage/assistants/{$assignment->uuid}/scope";
    $this->putJson($scope, ['courses' => [(string) $this->courseB->uuid]])->assertUnprocessable();
    $this->putJson($scope, ['courses' => [(string) $this->courseA->uuid]])->assertOk();

    $this->putJson("/api/v1/manage/assistants/{$assignment->uuid}/teacher", ['teacher' => (string) $this->b->uuid])
        ->assertOk()
        ->assertJsonPath('teacher.uuid', (string) $this->b->uuid)
        ->assertJsonPath('is_confined', false);

    ($this->as)($assistant);
    $this->getJson("/api/v1/courses/{$this->courseB->uuid}/tree")->assertOk();
    $this->getJson("/api/v1/courses/{$this->courseA->uuid}/tree")->assertNotFound();
});

it('lets nobody but the owner move an assistant, and never to a stranger', function (): void {
    $assignment = ($this->join)($this->a);
    $url = "/api/v1/manage/assistants/{$assignment->uuid}/teacher";

    foreach ([$this->a, $this->b, $assignment->assistant] as $reader) {
        ($this->as)($reader);
        $this->putJson($url, ['teacher' => (string) $this->b->uuid])->assertForbidden();
    }

    ($this->as)($this->owner);
    $this->putJson($url, ['teacher' => (string) $assignment->assistant->uuid])->assertUnprocessable();

    $assignment->forceFill(['revoked_at' => now()])->save();
    $this->putJson($url, ['teacher' => (string) $this->b->uuid])->assertUnprocessable();

    expect((int) $assignment->refresh()->teacher_user_id)->toBe((int) $this->a->getKey());
});
