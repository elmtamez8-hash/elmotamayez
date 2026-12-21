<?php

declare(strict_types=1);

use App\Modules\Courses\Models\Course;
use App\Modules\Tenancy\Support\Roles;
use App\Shared\Contracts\AssistantScopeDirectory;

/*
| Spec 043, T027 / SC-007 — the staff scope costs the same for a teacher with
| one course as with twenty, and a fan-out over many staff costs the same as
| over one. Measured as QUERY COUNTS, never milliseconds.
*/

beforeEach(function (): void {
    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($this->workspace, $this->owner);
    $this->ws = (int) $this->workspace->getKey();
});

function scopeCost(callable $work): int
{
    app(AssistantScopeDirectory::class)->forgetWorkspace(test()->ws);

    return countingQueries($work)[0];
}

it('resolves a teacher with twenty courses in the same three reads as with one', function (): void {
    [$small] = $this->addTeacher($this->workspace);
    [$large, $first] = $this->addTeacher($this->workspace);
    Course::factory()->count(19)->create(['workspace_id' => $this->ws, 'created_by' => $large->getKey()]);

    $scope = app(AssistantScopeDirectory::class);

    expect(scopeCost(fn () => $scope->scopedCourseIdsFor($small, $this->ws)))->toBeLessThanOrEqual(3)
        ->and(scopeCost(fn () => $scope->scopedCourseIdsFor($large, $this->ws)))->toBeLessThanOrEqual(3)
        ->and($scope->scopedCourseIdsFor($large, $this->ws))->toHaveCount(20);

    // Memoised: the second question in a request is free.
    expect(countingQueries(fn () => $scope->mayActOnCourse($large, $this->ws, (int) $first->getKey()))[0])->toBe(0);
});

it('answers a fan-out over ten staff at the cost of one', function (): void {
    $student = $this->addWorkspaceMember($this->workspace, Roles::STUDENT);
    [$one, $course] = $this->addTeacher($this->workspace);
    $this->createEnrollment($this->workspace, $course, $student);

    $ten = [(int) $one->getKey()];
    foreach (range(1, 9) as $i) {
        $ten[] = (int) $this->addTeacher($this->workspace)[0]->getKey();
    }

    $scope = app(AssistantScopeDirectory::class);
    $single = scopeCost(fn () => $scope->whoMayActOnStudent([(int) $one->getKey()], $this->ws, (int) $student->getKey()));
    $many = scopeCost(fn () => $scope->whoMayActOnStudent($ten, $this->ws, (int) $student->getKey()));

    expect($many)->toBe($single)
        ->and($scope->whoMayActOnStudent($ten, $this->ws, (int) $student->getKey()))->toBe([(int) $one->getKey()]);
});
