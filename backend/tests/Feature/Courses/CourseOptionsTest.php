<?php

declare(strict_types=1);

use App\Modules\Community\Models\AssistantAssignment;
use App\Modules\Community\Models\AssistantScope;
use App\Modules\Courses\Models\Course;
use App\Modules\Tenancy\Support\Roles;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;

/*
| `GET /courses/options` — the light read every course PICKER makes (the session
| scheduler, a new exam, assignments, announcements, boards, plans, unlock rules,
| the store form, the board export, the teacher's start card). They used to ask
| `/courses?per_page=200` and receive the whole authoring row — the Markdown
| source, its CommonMark render, the groups, the teacher's name — to read a uuid
| and a title.
|
| ⛔ THE LIST IS THE INDEX'S LIST. Both are served by one builder in
| `CourseController`, so a confined assistant's picker names exactly the courses
| their management list names, and a reader who cannot edit sees published ones
| only. The equality is asserted below rather than the builder trusted.
*/

beforeEach(function (): void {
    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($this->workspace, $this->owner);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->workspace->getKey());

    $this->near = Course::factory()->create(['workspace_id' => $this->workspace->getKey(), 'status' => 'draft']);
    $this->nearToo = Course::factory()->create(['workspace_id' => $this->workspace->getKey(), 'status' => 'published', 'visibility' => 'public']);
    $this->far = Course::factory()->create(['workspace_id' => $this->workspace->getKey(), 'status' => 'published', 'visibility' => 'public']);
});

/** @return list<string> */
function courseIndexUuids(): array
{
    return collect(test()->getJson('/api/v1/courses?per_page=200')->assertOk()->json('data'))->pluck('uuid')->all();
}

/** @return list<string> */
function courseOptionUuids(): array
{
    return collect(test()->getJson('/api/v1/courses/options')->assertOk()->json('data'))->pluck('uuid')->all();
}

it('names exactly the index\'s courses for a confined assistant', function (): void {
    $assistant = $this->addWorkspaceMember($this->workspace, Roles::ASSISTANT_TEACHER);
    $assignment = AssistantAssignment::factory()->create([
        'assistant_user_id' => $assistant->getKey(),
        'invited_by_user_id' => $this->owner->getKey(),
    ]);

    foreach ([$this->near, $this->nearToo] as $course) {
        AssistantScope::factory()->create([
            'assistant_assignment_id' => $assignment->getKey(),
            'course_id' => $course->getKey(),
        ]);
    }
    app()->forgetScopedInstances();

    Sanctum::actingAs($assistant);

    $index = courseIndexUuids();

    expect($index)->toEqualCanonicalizing([$this->near->uuid, $this->nearToo->uuid])
        ->and(courseOptionUuids())->toBe($index);
});

it('names exactly the index\'s courses for the owner, drafts included, newest first', function (): void {
    Sanctum::actingAs($this->owner);

    $index = courseIndexUuids();

    expect($index)->toHaveCount(3)
        ->and(courseOptionUuids())->toBe($index);
});

it('names published courses only to a reader who cannot edit', function (): void {
    $student = $this->addWorkspaceMember($this->workspace, Roles::STUDENT);

    Sanctum::actingAs($student);

    $index = courseIndexUuids();

    expect($index)->toEqualCanonicalizing([$this->nearToo->uuid, $this->far->uuid])
        ->and(courseOptionUuids())->toBe($index);
});

it('refuses a guest', function (): void {
    $this->getJson('/api/v1/courses/options')->assertUnauthorized();
});

it('sends the four fields a picker reads, and nothing authored', function (): void {
    $this->nearToo->forceFill(['is_free_enrollment' => true, 'description' => '*وصف*'])->save();

    Sanctum::actingAs($this->owner);

    $row = collect($this->getJson('/api/v1/courses/options')->assertOk()->json('data'))
        ->firstWhere('uuid', $this->nearToo->uuid);

    expect($row)->toBe([
        'uuid' => $this->nearToo->uuid,
        'title' => $this->nearToo->title,
        'status' => 'published',
        'is_free' => true,
    ]);
});

it('reads a constant number of queries however many courses there are', function (): void {
    Sanctum::actingAs($this->owner);

    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/v1/courses/options')->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    // Warm until steady (the per-request memos and the permission cache).
    $count();
    $count();
    $few = $count();

    Course::factory()->count(20)->create(['workspace_id' => $this->workspace->getKey()]);

    expect($count())->toBe($few);
});
