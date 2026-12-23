<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Courses\Enums\ContentStatus;
use App\Modules\Courses\Models\Chapter;
use App\Modules\Courses\Models\Course;
use App\Modules\Courses\Models\Lesson;
use App\Modules\Courses\Models\Section;
use App\Modules\Learning\Models\Enrollment;
use App\Modules\Media\Actions\IssuePlaybackGrant;
use App\Modules\Tenancy\Support\Roles;
use App\Shared\Support\WorkspaceContext;
use Laravel\Sanctum\Sanctum;

/*
| A published PRIVATE course belongs to the students enrolled in it and to its
| own staff (owner decision 2026-12-23).
|
| ⚠️ EVERY REFUSAL HAS A PUBLIC TWIN IN THE SAME TEST. «Refused» alone is green
| against a door that refuses everybody.
*/

beforeEach(function (): void {
    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();

    $make = fn (array $attributes): Course => app(WorkspaceContext::class)->forWorkspace(
        $this->workspace,
        fn (): Course => Course::factory()->published()->create([
            'workspace_id' => $this->workspace->getKey(),
            'created_by' => $this->owner->getKey(),
            'is_free_enrollment' => true,
            ...$attributes,
        ]),
    );

    $this->public = $make(['title' => 'PUBLIC_COURSE']);
    $this->private = $make(['title' => 'PRIVATE_COURSE', 'visibility' => 'private']);
    $this->hidden = $make(['title' => 'HIDDEN_COURSE', 'visibility' => 'hidden']);

    $this->stranger = User::factory()->create(['last_workspace_id' => null]);
});

function actAsReader(User $user): void
{
    app()->forgetInstance(WorkspaceContext::class);
    app()->forgetScopedInstances();
    Sanctum::actingAs($user);
}

it('refuses a stranger the page, the outline and the free enrolment of a private or hidden course', function (): void {
    actAsReader($this->stranger);

    foreach ([$this->private, $this->hidden] as $course) {
        $this->getJson("/api/v1/courses/{$course->uuid}")->assertForbidden();
        $this->getJson("/api/v1/courses/{$course->getKey()}")->assertForbidden();
        $this->getJson("/api/v1/courses/{$course->uuid}/sections")->assertForbidden();
        $this->postJson("/api/v1/courses/{$course->uuid}/enroll")->assertForbidden();
    }

    expect(Enrollment::query()->withoutWorkspaceScope()->count())->toBe(0);

    $this->getJson("/api/v1/courses/{$this->public->uuid}")->assertOk();
    $this->getJson("/api/v1/courses/{$this->public->uuid}/sections")->assertOk();
    $this->postJson("/api/v1/courses/{$this->public->uuid}/enroll")->assertCreated();
});

it('opens a private course to its enrolled student and to its own staff', function (): void {
    $this->createEnrollment($this->workspace, $this->private, $this->stranger);
    $assistant = $this->addWorkspaceMember($this->workspace, Roles::ASSISTANT_TEACHER);

    foreach ([$this->stranger, $this->owner, $assistant] as $reader) {
        actAsReader($reader);
        $this->getJson("/api/v1/courses/{$this->private->uuid}")->assertOk();
        $this->getJson("/api/v1/courses/{$this->private->uuid}/sections")->assertOk();
    }

    // Enrolled in one private course is not enrolled in the other.
    actAsReader($this->stranger);
    $this->getJson("/api/v1/courses/{$this->hidden->uuid}")->assertForbidden();
});

it('lists a private course to a student member only once they are enrolled in it', function (): void {
    $member = $this->addWorkspaceMember($this->workspace, Roles::STUDENT);
    $this->createEnrollment($this->workspace, $this->private, $member);

    $titles = function (User $reader, string $path): array {
        actAsReader($reader);

        return collect($this->getJson("/api/v1/{$path}")->assertOk()->json('data'))->pluck('title')->sort()->values()->all();
    };

    foreach (['courses', 'courses/options', 'courses?search=COURSE'] as $path) {
        expect($titles($member, $path))->toBe(['PRIVATE_COURSE', 'PUBLIC_COURSE'])
            ->and($titles($this->owner, $path))->toBe($path === 'courses?search=COURSE' ? [] : ['HIDDEN_COURSE', 'PRIVATE_COURSE', 'PUBLIC_COURSE']);
    }

    // The credit picker names courses of a teacher one studies with.
    expect($titles($member, 'billing/purchasable-courses'))->toBe(['PRIVATE_COURSE', 'PUBLIC_COURSE']);
});

it('keeps the open lessons of a private course for the people in it, at both doors', function (): void {
    $lessonIn = fn (Course $course): Lesson => app(WorkspaceContext::class)->forWorkspace($this->workspace, function () use ($course): Lesson {
        $parents = ['workspace_id' => $this->workspace->getKey(), 'course_id' => $course->getKey(), 'status' => ContentStatus::Published];
        $section = Section::factory()->create($parents);
        $chapter = Chapter::factory()->create([...$parents, 'section_id' => $section->getKey()]);

        return Lesson::factory()->create([
            ...$parents,
            'section_id' => $section->getKey(),
            'chapter_id' => $chapter->getKey(),
            'type' => 'article',
            'content' => 'OPEN_LESSON_BODY',
            'is_free' => true,
        ]);
    });

    $private = $lessonIn($this->private);
    $public = $lessonIn($this->public);

    actAsReader($this->stranger);
    $grants = app(IssuePlaybackGrant::class);

    $this->getJson("/api/v1/learn/lessons/{$private->uuid}")->assertNotFound();
    $this->getJson("/api/v1/learn/lessons/{$public->uuid}")->assertOk();

    expect($grants->mayWatch($private->fresh(), $this->stranger))->toBeFalse()
        ->and($grants->mayWatch($public->fresh(), $this->stranger))->toBeTrue()
        ->and($grants->mayWatchMany([$private->fresh(), $public->fresh()], $this->stranger))
        ->toBe([$private->getKey() => false, $public->getKey() => true]);

    $this->createEnrollment($this->workspace, $this->private, $this->stranger);
    actAsReader($this->stranger);

    $this->getJson("/api/v1/learn/lessons/{$private->uuid}")->assertOk();
});
