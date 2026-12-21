<?php

declare(strict_types=1);

use App\Modules\Community\Models\AssistantAssignment;
use App\Modules\Courses\Models\Course;
use App\Modules\Courses\Support\BackfillCourseTeachers;
use App\Modules\Marketplace\Models\TeacherProfile;
use App\Modules\Tenancy\Support\Roles;
use Illuminate\Support\Facades\DB;

// Spec 043, T011 — FR-020's three rules, applied once to rows still NULL.

beforeEach(function (): void {
    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($this->workspace, $this->owner);
});

function unstamped(array $attributes): Course
{
    $course = Course::factory()->create(['workspace_id' => test()->workspace->getKey()] + $attributes);
    DB::table('courses')->where('id', $course->getKey())->update(['teacher_user_id' => null]);

    return $course;
}

function teacherOf(Course $course): ?int
{
    $id = DB::table('courses')->where('id', $course->getKey())->value('teacher_user_id');

    return $id === null ? null : (int) $id;
}

it('stamps the creator who teaches here', function (): void {
    $teacher = $this->addWorkspaceMember($this->workspace, Roles::TEACHER);
    $course = unstamped(['created_by' => $teacher->getKey()]);

    app(BackfillCourseTeachers::class)();

    expect(teacherOf($course))->toBe((int) $teacher->getKey());
});

it('passes a creator who became an assistant to the profile teacher', function (): void {
    $creator = $this->addWorkspaceMember($this->workspace, Roles::TEACHER);
    AssistantAssignment::factory()->create(['assistant_user_id' => $creator->getKey()]);
    $teacher = $this->addWorkspaceMember($this->workspace, Roles::TEACHER);
    $profile = TeacherProfile::factory()->create(['user_id' => $teacher->getKey(), 'workspace_id' => $this->workspace->getKey()]);

    $course = unstamped(['created_by' => $creator->getKey(), 'teacher_profile_id' => $profile->getKey()]);

    app(BackfillCourseTeachers::class)();

    expect(teacherOf($course))->toBe((int) $teacher->getKey());
});

it('never takes the owner from a pricing-fallback profile', function (): void {
    $creator = $this->addWorkspaceMember($this->workspace, Roles::TEACHER);
    $ownerProfile = TeacherProfile::factory()->create(['user_id' => $this->owner->getKey(), 'workspace_id' => $this->workspace->getKey()]);
    $course = unstamped(['created_by' => $creator->getKey(), 'teacher_profile_id' => $ownerProfile->getKey()]);
    $this->workspace->members()->detach($creator->getKey());

    app(BackfillCourseTeachers::class)();

    expect(teacherOf($course))->toBeNull();
});

it('leaves a departed creator\'s course and a deleted one without a teacher, idempotently', function (): void {
    $gone = $this->addWorkspaceMember($this->workspace, Roles::TEACHER);
    $course = unstamped(['created_by' => $gone->getKey()]);
    $this->workspace->members()->detach($gone->getKey());

    $stays = $this->addWorkspaceMember($this->workspace, Roles::TEACHER);
    $deleted = unstamped(['created_by' => $stays->getKey()]);
    $deleted->delete();

    expect(app(BackfillCourseTeachers::class)())->toBe(1)
        ->and(teacherOf($course))->toBeNull()
        ->and(teacherOf($deleted))->toBe((int) $stays->getKey())
        ->and(app(BackfillCourseTeachers::class)())->toBe(0);
});
