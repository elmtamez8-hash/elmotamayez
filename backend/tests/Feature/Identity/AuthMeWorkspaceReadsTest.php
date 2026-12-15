<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Identity\Support\PlatformRole;
use App\Shared\Middleware\RefuseStaleWorkspace;
use App\Shared\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/*
| `/auth/me` for a staff account read the same rows twice in one request:
| `RefuseStaleWorkspace` fetched the resolved workspace's uuid and
| `UserResource::currentWorkspace()` fetched the same row again, and
| `dataSubjectRoles()` asked `role != student` with `exists()` right beside
| `workplaces()` asking it with `get()`.
|
| ⚠️ COUNTED ON A FRESH CONTEXT. The test process keeps one app across requests,
| so a warmed singleton would show savings FPM never gets — each counted request
| starts from a new `WorkspaceContext`, as a real request does.
*/

/**
 * @param  list<array{query: string}>  $log
 * @return array{row: int, teaches: int}
 */
function workspaceReadsIn(array $log): array
{
    $row = 0;
    $teaches = 0;

    foreach ($log as $entry) {
        $sql = $entry['query'];

        if (preg_match('/from "workspaces" where "workspaces"\."id" = \?/', $sql) === 1) {
            $row++;
        }

        if (str_starts_with($sql, 'select exists(') && str_contains($sql, '"workspace_members"."role" != ?')) {
            $teaches++;
        }
    }

    return ['row' => $row, 'teaches' => $teaches];
}

/** @return array{0: list<array{query: string}>, 1: mixed} */
function loggingQueries(callable $work): array
{
    DB::enableQueryLog();
    DB::flushQueryLog();

    $result = $work();

    /** @var list<array{query: string}> $log */
    $log = DB::getQueryLog();
    DB::disableQueryLog();

    return [$log, $result];
}

it('reads the resolved workspace row once and asks «teaches» once on a staff /auth/me', function (): void {
    [$workspace, $teacher] = $this->createWorkspaceWithOwner(['name' => 'مكان المدرّس']);

    Sanctum::actingAs($teacher);
    $this->getJson('/api/v1/auth/me')->assertOk();
    $this->getJson('/api/v1/auth/me')->assertOk();

    $this->asGuest();

    [$log, $response] = loggingQueries(fn () => $this->withHeader(RefuseStaleWorkspace::HEADER, (string) $workspace->uuid)
        ->getJson('/api/v1/auth/me')
        ->assertOk());

    // The answers are unchanged — a cheaper payload that dropped a key is a regression.
    expect($response->json('current_workspace'))->toBe(['uuid' => (string) $workspace->uuid, 'name' => 'مكان المدرّس'])
        ->and($response->json('data_subject_roles'))->toBe([PlatformRole::Teacher->value])
        ->and($response->json('workspaces.0.name'))->toBe('مكان المدرّس');

    expect(workspaceReadsIn($log))->toBe(['row' => 1, 'teaches' => 0]);
});

it('takes the current workspace from the places list when no header was sent', function (): void {
    [$workspace, $teacher] = $this->createWorkspaceWithOwner(['name' => 'مكان المدرّس']);

    Sanctum::actingAs($teacher);
    $this->getJson('/api/v1/auth/me')->assertOk();
    $this->getJson('/api/v1/auth/me')->assertOk();

    $this->asGuest();

    [$log, $response] = loggingQueries(fn () => $this->getJson('/api/v1/auth/me')->assertOk());

    expect($response->json('current_workspace.uuid'))->toBe((string) $workspace->uuid)
        ->and(workspaceReadsIn($log))->toBe(['row' => 0, 'teaches' => 0]);
});

it('still asks «teaches» on its own for a student, and answers what it answered before', function (): void {
    [$studiesAt] = $this->createWorkspaceWithOwner();
    [$teachesAt] = $this->createWorkspaceWithOwner(['name' => 'حيث يدرّس']);

    $student = User::factory()->create(['platform_role' => PlatformRole::Student]);

    Sanctum::actingAs($student);
    expect($this->getJson('/api/v1/auth/me')->assertOk()->json('data_subject_roles'))
        ->toBe([PlatformRole::Student->value]);

    // A null-role account held as a student here and as a teacher there: the
    // places list (and so «teaches») comes from the teacher row alone.
    $person = User::factory()->create(['platform_role' => null]);
    $this->addWorkspaceMember($studiesAt, 'student', $person);
    $person->forceFill(['last_workspace_id' => $studiesAt->getKey()])->save();

    $this->asGuest();
    Sanctum::actingAs($person->refresh());

    $alone = $this->getJson('/api/v1/auth/me')->assertOk();
    expect($alone->json('workspaces'))->toBe([])
        ->and($alone->json('data_subject_roles'))->toBe([
            PlatformRole::Student->value, PlatformRole::Teacher->value, PlatformRole::Parent->value,
        ])
        // Resolved where they study, which is not a place they work: still named.
        ->and($alone->json('current_workspace.uuid'))->toBe((string) $studiesAt->uuid);

    $this->addWorkspaceMember($teachesAt, 'teacher', $person);
    $this->asGuest();
    Sanctum::actingAs($person->refresh());

    expect($this->getJson('/api/v1/auth/me')->assertOk()->json('data_subject_roles'))
        ->toBe([PlatformRole::Teacher->value]);
});

it('keys the workspace summary by id, so forWorkspace() switches the answer and restores it', function (): void {
    [$a, $teacher] = $this->createWorkspaceWithOwner(['name' => 'مكان أ']);
    [$b] = $this->createWorkspaceWithOwner(['name' => 'مكان ب']);

    $this->setCurrentWorkspace($a, $teacher);
    $context = app(WorkspaceContext::class);

    expect($context->summaryOf((int) $context->id()))->toBe(['uuid' => (string) $a->uuid, 'name' => 'مكان أ']);

    $inside = $context->forWorkspace($b, fn () => $context->summaryOf((int) $context->id()));
    expect($inside)->toBe(['uuid' => (string) $b->uuid, 'name' => 'مكان ب'])
        ->and($context->summaryOf((int) $context->id()))->toBe(['uuid' => (string) $a->uuid, 'name' => 'مكان أ']);

    // Nested, and with the callback throwing: the outer answer is back after both.
    try {
        $context->forWorkspace($b, function () use ($context, $a): void {
            $context->forWorkspace($a, fn () => expect($context->summaryOf((int) $context->id())['name'])->toBe('مكان أ'));
            expect($context->summaryOf((int) $context->id())['name'])->toBe('مكان ب');

            throw new RuntimeException('boom');
        });
    } catch (RuntimeException) {
    }

    expect($context->summaryOf((int) $context->id())['name'])->toBe('مكان أ');
});

it('never remembers a miss, and keeps the entry it held across one', function (): void {
    [$a] = $this->createWorkspaceWithOwner(['name' => 'مكان أ']);

    $this->asGuest();
    $context = app(WorkspaceContext::class);

    [$log] = loggingQueries(function () use ($context, $a): void {
        expect($context->summaryOf((int) $a->getKey())['name'])->toBe('مكان أ');
        expect($context->summaryOf(999_999))->toBeNull();
        expect($context->summaryOf(999_999))->toBeNull();
    });

    // One read for $a, then one per miss: a stored miss would answer the second without a read.
    expect(workspaceReadsIn($log)['row'])->toBe(3);

    // …and the miss did not displace the entry for $a.
    [$log] = loggingQueries(fn () => expect($context->summaryOf((int) $a->getKey())['name'])->toBe('مكان أ'));
    expect(workspaceReadsIn($log)['row'])->toBe(0);
});

it('keeps a name for the life of its context, and a fresh context reads a rename afresh', function (): void {
    [$a] = $this->createWorkspaceWithOwner(['name' => 'قبل']);

    $this->asGuest();
    $old = app(WorkspaceContext::class);
    expect($old->summaryOf((int) $a->getKey())['name'])->toBe('قبل');

    $a->forceFill(['name' => 'بعد'])->save();

    // The limit the docblock names: the same context still answers what it read.
    expect($old->summaryOf((int) $a->getKey())['name'])->toBe('قبل');

    $this->asGuest();
    $fresh = app(WorkspaceContext::class);
    expect($fresh)->not->toBe($old)
        ->and($fresh->summaryOf((int) $a->getKey())['name'])->toBe('بعد');
});

/*
| Every other staff request (the bell, the board beat) reads the row ONCE, in
| `RefuseStaleWorkspace`, and nothing else in the request names it — so the
| per-id read saves nothing there and this case is a floor, not a gain: it was
| one before the change too. It holds the guard's own read at one.
*/
it('reads the resolved workspace row once on an ordinary staff request', function (): void {
    [$workspace, $teacher] = $this->createWorkspaceWithOwner();

    Sanctum::actingAs($teacher);
    $this->getJson('/api/v1/notifications/unread-count')->assertOk();
    $this->getJson('/api/v1/notifications/unread-count')->assertOk();

    $this->asGuest();

    [$log] = loggingQueries(fn () => $this->withHeader(RefuseStaleWorkspace::HEADER, (string) $workspace->uuid)
        ->getJson('/api/v1/notifications/unread-count')
        ->assertOk());

    expect(workspaceReadsIn($log)['row'])->toBe(1);
});
