<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Courses\Models\Course;
use App\Modules\Learning\Models\Enrollment;
use App\Modules\Tenancy\Support\Roles;
use App\Shared\Contracts\CohortDirectory;
use App\Shared\Support\WorkspaceContext;
use Laravel\Sanctum\Sanctum;

/*
| The teacher's join link into a free private course (owner decision 2026-12-24).
*/

beforeEach(function (): void {
    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();

    $this->course = app(WorkspaceContext::class)->forWorkspace($this->workspace, fn (): Course => Course::factory()->published()->create([
        'workspace_id' => $this->workspace->getKey(),
        'created_by' => $this->owner->getKey(),
        'title' => 'PRIVATE_COURSE',
        'visibility' => 'private',
        'is_free_enrollment' => true,
    ]));

    $this->student = User::factory()->create(['last_workspace_id' => null]);

    $this->as = function (User $user): void {
        app()->forgetInstance(WorkspaceContext::class);
        app()->forgetScopedInstances();
        Sanctum::actingAs($user);
    };

    $this->link = function (): string {
        ($this->as)($this->owner);

        return (string) $this->postJson("/api/v1/courses/{$this->course->uuid}/join-link")->assertOk()->json('data.token');
    };
});

it('names the course to a visitor with no account and nothing more', function (): void {
    $this->course->forceFill(['join_token' => 'tok-1'])->save();

    $this->getJson('/api/v1/course-invites/tok-1')->assertOk()->assertExactJson(['data' => [
        'title' => 'PRIVATE_COURSE',
        'teacher_name' => $this->owner->name,
    ]]);
    $this->postJson('/api/v1/course-invites/tok-1/join')->assertUnauthorized();
});

it('brings a student into a private course, once, and opens it to them', function (): void {
    $token = ($this->link)();

    ($this->as)($this->student);
    $this->getJson("/api/v1/courses/{$this->course->uuid}")->assertForbidden();

    $this->postJson("/api/v1/course-invites/{$token}/join")->assertCreated()->assertJsonPath('course_uuid', $this->course->uuid);
    $this->postJson("/api/v1/course-invites/{$token}/join")->assertOk();

    $this->getJson("/api/v1/courses/{$this->course->uuid}")->assertOk();
    expect(Enrollment::query()->withoutWorkspaceScope()->count())->toBe(1);
});

it('kills the old link on renewal and every link on switching it off', function (): void {
    $old = ($this->link)();
    $new = ($this->link)();
    expect($new)->not->toBe($old);

    $this->getJson("/api/v1/course-invites/{$old}")->assertNotFound();
    $this->getJson("/api/v1/course-invites/{$new}")->assertOk();

    $this->deleteJson("/api/v1/courses/{$this->course->uuid}/join-link")->assertOk()->assertJsonPath('data.token', null);

    ($this->as)($this->student);
    $this->postJson("/api/v1/course-invites/{$new}/join")->assertNotFound();
    expect(Enrollment::query()->withoutWorkspaceScope()->count())->toBe(0);
});

it('opens nothing once the course is paid, a draft or deleted', function (array $change): void {
    $token = ($this->link)();
    $this->course->refresh()->forceFill($change)->save();

    ($this->as)($this->student);
    $this->getJson("/api/v1/course-invites/{$token}")->assertNotFound();
    $this->postJson("/api/v1/course-invites/{$token}/join")->assertNotFound();
})->with([
    'paid' => [['is_free_enrollment' => false]],
    'draft' => [['status' => 'draft']],
    'deleted' => [['deleted_at' => '2026-12-01 00:00:00']],
]);

it('refuses a teaching account, a full course and an enrolment the platform closed', function (): void {
    $token = ($this->link)();

    // The owner themselves, pressing their own link.
    $this->postJson("/api/v1/course-invites/{$token}/join")->assertUnprocessable();

    $closed = $this->createEnrollment($this->workspace, $this->course, $this->student);
    $closed->forceFill(['status' => 'expired'])->save();
    ($this->as)($this->student);
    $this->postJson("/api/v1/course-invites/{$token}/join")->assertUnprocessable();
    expect($closed->refresh()->status)->toBe('expired');

    $this->mock(CohortDirectory::class)->shouldReceive('courseIsFull')->andReturn(true);
    ($this->as)(User::factory()->create(['last_workspace_id' => null]));
    $this->postJson("/api/v1/course-invites/{$token}/join")->assertUnprocessable()->assertJsonPath('code', 'course_full');
});

it('is the course teacher\'s to manage — not an assistant\'s, a colleague\'s or a student\'s', function (): void {
    $url = "/api/v1/courses/{$this->course->uuid}/join-link";
    $assistant = $this->addWorkspaceMember($this->workspace, Roles::ASSISTANT_TEACHER);
    $colleague = $this->addWorkspaceMember($this->workspace, Roles::TEACHER);

    // A colleague is told the course is not there (`StaffScope::rowRefusal()`).
    foreach ([[$assistant, 403], [$colleague, 404], [$this->student, 403]] as [$reader, $status]) {
        ($this->as)($reader);
        $this->getJson($url)->assertStatus($status);
        $this->postJson($url)->assertStatus($status);
        $this->deleteJson($url)->assertStatus($status);
    }

    expect($this->course->refresh()->join_token)->toBeNull();
});

it('never leaves the server inside a serialised course', function (): void {
    $token = ($this->link)();

    expect($this->course->refresh()->toJson())->not->toContain($token);
    expect($this->getJson("/api/v1/courses/{$this->course->uuid}")->assertOk()->getContent())->not->toContain($token);
});
