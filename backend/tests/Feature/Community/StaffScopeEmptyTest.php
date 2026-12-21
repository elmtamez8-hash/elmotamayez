<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Community\Models\AssistantAssignment;
use App\Modules\Courses\Models\Course;
use App\Modules\Tenancy\Support\Roles;
use App\Shared\Contracts\AssistantScopeDirectory;

/*
| Spec 043, T026 — «no course» is NOTHING, never everything (FR-006).
|
| Before 043 the directory answered `null` (unrestricted) for anyone who was not
| a confined assistant. Every reader below would have passed every door. Each
| case is checked beside the owner, who must still read `null` — or a directory
| that answered `[]` for everybody would be green here too.
*/

beforeEach(function (): void {
    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($this->workspace, $this->owner);
    $this->ws = (int) $this->workspace->getKey();

    $this->course = Course::factory()->create(['workspace_id' => $this->ws]);
    $this->student = $this->addWorkspaceMember($this->workspace, Roles::STUDENT);
    $this->createEnrollment($this->workspace, $this->course, $this->student);
});

function staffEmptyReaders(): array
{
    return [
        // Bound datasets: Pest calls each closure on the test, after `beforeEach`.
        'a teacher with no courses' => fn (): User => $this->addWorkspaceMember($this->workspace, Roles::TEACHER),
        'a paused assistant' => function (): User {
            $assistant = $this->addWorkspaceMember($this->workspace, Roles::ASSISTANT_TEACHER);
            AssistantAssignment::factory()->paused()->create(['assistant_user_id' => $assistant->getKey()]);

            return $assistant;
        },
    ];
}

it('gives an empty scope to a reader who owns nothing', function (User $reader): void {
    $scope = app(AssistantScopeDirectory::class);
    $scope->forgetWorkspace($this->ws);

    expect($scope->scopedCourseIdsFor($reader, $this->ws))->toBe([])
        ->and($scope->mayActOnCourse($reader, $this->ws, null))->toBeFalse()
        ->and($scope->mayActOnCourse($reader, $this->ws, (int) $this->course->getKey()))->toBeFalse()
        ->and($scope->scopedStudentIdsFor($reader, $this->ws))->toBe([])
        ->and($scope->whoMayActOnStudent([(int) $reader->getKey()], $this->ws, (int) $this->student->getKey()))->toBe([])
        ->and($scope->actsForWholeAcademy($reader, $this->ws))->toBeFalse();

    expect($scope->scopedCourseIdsFor($this->owner, $this->ws))->toBeNull()
        ->and($scope->actsForWholeAcademy($this->owner, $this->ws))->toBeTrue();
})->with(staffEmptyReaders());

it('gives a teacher their own courses and nothing of a colleague', function (): void {
    [$teacher, $own] = $this->addTeacher($this->workspace);
    $scope = app(AssistantScopeDirectory::class);

    expect($scope->scopedCourseIdsFor($teacher, $this->ws))->toBe([(int) $own->getKey()])
        ->and($scope->mayActOnCourse($teacher, $this->ws, (int) $this->course->getKey()))->toBeFalse()
        ->and($scope->mayActOnStudent($teacher, $this->ws, (int) $this->student->getKey()))->toBeFalse();
});

it('does not let a batched fan-out widen a later single check in the same request', function (): void {
    $teacher = $this->addWorkspaceMember($this->workspace, Roles::TEACHER);
    $scope = app(AssistantScopeDirectory::class);
    $scope->forgetWorkspace($this->ws);

    // The chat fan-out runs first and fills the memo for both people …
    $scope->whoMayActOnStudent([(int) $this->owner->getKey(), (int) $teacher->getKey()], $this->ws, (int) $this->student->getKey());

    // … and the single check after it must still refuse the colleague.
    expect($scope->mayActOnCourse($teacher, $this->ws, (int) $this->course->getKey()))->toBeFalse();
});

it('leaves a learner — a student pivot or no pivot at all — unbound, and never whole-academy staff', function (): void {
    $scope = app(AssistantScopeDirectory::class);

    foreach ([$this->student, User::factory()->create()] as $learner) {
        expect($scope->scopedCourseIdsFor($learner, $this->ws))->toBeNull()
            ->and($scope->actsForWholeAcademy($learner, $this->ws))->toBeFalse();
    }
});

it('acts for the whole academy for a co-owner', function (): void {
    $coOwner = $this->addWorkspaceMember($this->workspace, Roles::TENANT_OWNER);

    expect(app(AssistantScopeDirectory::class)->scopedCourseIdsFor($coOwner, $this->ws))->toBeNull();
});
