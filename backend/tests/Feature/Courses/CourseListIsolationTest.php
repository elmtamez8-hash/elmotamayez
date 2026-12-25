<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Courses\Models\Course;
use Laravel\Sanctum\Sanctum;

/*
| Spec 043, T031 — the course list is the reader's own, and the COUNT agrees.
|
| A has more courses than a page holds, so a filter applied after pagination
| (or a total counted before it) shows up as a wrong `meta.total`/`last_page`,
| not merely a missing row.
*/

beforeEach(function (): void {
    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($this->workspace, $this->owner);

    [$this->a, $first] = $this->addTeacher($this->workspace);
    $this->aCourses = collect([$first])->merge(Course::factory()->count(2)->create([
        'workspace_id' => $this->workspace->getKey(), 'created_by' => $this->a->getKey(),
    ]));
    [$this->b, $this->bCourse] = $this->addTeacher($this->workspace);
    $this->ownerCourse = Course::factory()->create(['workspace_id' => $this->workspace->getKey()]);
    $this->loose = Course::factory()->create(['workspace_id' => $this->workspace->getKey(), 'teacher_user_id' => null]);
});

/** @return array{0: list<string>, 1: int, 2: int} every uuid over every page, the total, the last page */
function listAs(User $reader, string $query = ''): array
{
    Sanctum::actingAs($reader);
    $uuids = [];
    $page = 1;

    do {
        $body = test()->getJson("/api/v1/courses?per_page=2&page={$page}{$query}")->assertOk()->json();
        $uuids = [...$uuids, ...array_column($body['data'], 'uuid')];
    } while ($page++ < $body['meta']['last_page']);

    return [$uuids, $body['meta']['total'], $body['meta']['last_page']];
}

it('lists a teacher their own courses alone, with a total and pages that agree', function (): void {
    [$uuids, $total, $last] = listAs($this->a);

    expect($uuids)->toEqualCanonicalizing($this->aCourses->pluck('uuid')->map(fn ($u) => (string) $u)->all())
        ->and($total)->toBe(3)
        ->and($last)->toBe(2);

    [$bUuids, $bTotal] = listAs($this->b);
    expect($bUuids)->toBe([(string) $this->bCourse->uuid])->and($bTotal)->toBe(1);
});

it('lists the owner every course, and filters it by teacher or «بلا مدرس»', function (): void {
    [, $total] = listAs($this->owner);
    expect($total)->toBe(6);

    [$byA, $aTotal] = listAs($this->owner, '&teacher='.$this->a->uuid);
    expect($byA)->toEqualCanonicalizing($this->aCourses->pluck('uuid')->map(fn ($u) => (string) $u)->all())
        ->and($aTotal)->toBe(3);

    [$none] = listAs($this->owner, '&teacher=none');
    expect($none)->toBe([(string) $this->loose->uuid]);
});

it('names each row\'s stored teacher, and null for a course with none', function (): void {
    Sanctum::actingAs($this->owner);
    $rows = collect($this->getJson('/api/v1/courses?per_page=50')->assertOk()->json('data'))->keyBy('uuid');

    expect($rows[(string) $this->bCourse->uuid]['teacher'])->toBe(['uuid' => (string) $this->b->uuid, 'name' => $this->b->name])
        ->and($rows[(string) $this->loose->uuid]['teacher'])->toBeNull();
});

it('ignores the teacher filter from a teacher — their list is already theirs', function (): void {
    [$uuids] = listAs($this->a, '&teacher=none');

    expect($uuids)->toHaveCount(3);
});

it('builds a fixture course that has a teacher, or every isolation test here would pass on «nobody»', function (): void {
    [$workspace, $owner] = $this->createWorkspaceWithOwner();

    expect(Course::factory()->create(['workspace_id' => $workspace->getKey()])->teacher_user_id)->toBe((int) $owner->getKey());
});
