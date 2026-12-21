<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Courses\Models\Course;
use App\Modules\Tenancy\Support\Roles;
use App\Shared\Contracts\AssistantScopeDirectory;
use Laravel\Sanctum\Sanctum;

/*
| Spec 043, T024 — a teacher never reaches a colleague's course (SC-001).
|
| Every row asks FOUR things, because each one alone can be green for the wrong
| reason: the owner is let in (the door is not simply shut), A is let in on
| their own course (the permission is held), B gets 404 on A's (the wall), and
| B is let in on their OWN mirror course (B is not merely missing a permission).
| «Let in» is «neither 403 nor 404»: a body the door rejects (422) still passed it.
*/

beforeEach(function (): void {
    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($this->workspace, $this->owner);

    [$this->a, $this->courseA] = $this->addTeacher($this->workspace);
    [$this->b, $this->courseB] = $this->addTeacher($this->workspace);
});

function colleagueDoors(): array
{
    return [
        'view' => ['get', '/api/v1/courses/%s'],
        'tree' => ['get', '/api/v1/courses/%s/tree'],
        'update' => ['put', '/api/v1/courses/%s'],
        'publish' => ['post', '/api/v1/courses/%s/publish'],
        'add a section' => ['post', '/api/v1/courses/%s/sections'],
        'delete' => ['delete', '/api/v1/courses/%s'],
    ];
}

function knock(User $actor, string $method, string $path, Course $course): int
{
    Sanctum::actingAs($actor);

    return test()->json(strtoupper($method), sprintf($path, $course->uuid))->status();
}

it('keeps a colleague out of a course with a 404 and lets its owners in', function (string $method, string $path): void {
    expect(knock($this->b, $method, $path, $this->courseA))->toBe(404)
        ->and(knock($this->a, $method, $path, $this->courseA))->not->toBeIn([403, 404])
        ->and(knock($this->b, $method, $path, $this->courseB))->not->toBeIn([403, 404])
        ->and($this->courseA->workspace_id)->toBe($this->courseB->workspace_id);
})->with(colleagueDoors());

it('lets the owner and a co-owner into every teacher\'s course', function (string $method, string $path): void {
    $coOwner = $this->addWorkspaceMember($this->workspace, Roles::TENANT_OWNER);

    expect(knock($this->owner, $method, $path, $this->courseA))->not->toBeIn([403, 404])
        ->and(knock($coOwner, $method, $path, $this->courseB))->not->toBeIn([403, 404]);
})->with(colleagueDoors());

it('lets the owner\'s unconfined assistant do course-less work and keeps them out of a colleague\'s course', function (): void {
    $assistant = $this->addWorkspaceMember($this->workspace, Roles::ASSISTANT_TEACHER);
    $this->appointAssistant($assistant, $this->owner);
    $scope = app(AssistantScopeDirectory::class);
    $ws = (int) $this->workspace->getKey();

    // Owner decision 2026-12-21: academy-wide and course-less work, yes …
    expect($scope->mayActOnCourse($assistant, $ws, null))->toBeTrue()
        // … a colleague teacher's course, no — and never whole-academy staff.
        ->and($scope->mayActOnCourse($assistant, $ws, (int) $this->courseA->getKey()))->toBeFalse()
        ->and($scope->actsForWholeAcademy($assistant, $ws))->toBeFalse()
        ->and(knock($assistant, 'get', '/api/v1/courses/%s', $this->courseA))->toBe(404);

    // A teacher's own assistant does no course-less work.
    $theirs = $this->addWorkspaceMember($this->workspace, Roles::ASSISTANT_TEACHER);
    $this->appointAssistant($theirs, $this->a);
    expect($scope->mayActOnCourse($theirs, $ws, null))->toBeFalse()
        ->and($scope->mayActOnCourse($theirs, $ws, (int) $this->courseA->getKey()))->toBeTrue();
});

it('lists only the teacher\'s own courses to them', function (): void {
    Sanctum::actingAs($this->b);

    $uuids = collect($this->getJson('/api/v1/courses')->assertOk()->json('data'))->pluck('uuid');

    expect($uuids)->toContain($this->courseB->uuid)->not->toContain($this->courseA->uuid);
})->skip('batch B (T032) narrows the list; the row doors close in batch A');
