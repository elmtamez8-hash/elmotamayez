<?php

declare(strict_types=1);

use App\Modules\Assessments\Models\Exam;
use App\Modules\Assessments\Models\Question;
use App\Modules\Courses\Models\Lesson;
use App\Modules\Payments\Models\Order;
use Laravel\Sanctum\Sanctum;

/*
| Spec 043, batch B (US2) — what hangs off a course follows its teacher: the
| bank question (by its lesson), the order (by its course), and every row a
| form REFERENCES. B is let into their own and refused A's with a 404 — the
| same answer a row that does not exist gives.
*/

beforeEach(function (): void {
    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($this->workspace, $this->owner);

    [$this->a, $this->courseA] = $this->addTeacher($this->workspace);
    [$this->b, $this->courseB] = $this->addTeacher($this->workspace);

    $this->lessonA = Lesson::factory()->create(['workspace_id' => $this->workspace->getKey(), 'course_id' => $this->courseA->getKey()]);
    $this->lessonB = Lesson::factory()->create(['workspace_id' => $this->workspace->getKey(), 'course_id' => $this->courseB->getKey()]);
    $this->questionA = Question::factory()->create(['workspace_id' => $this->workspace->getKey(), 'lesson_id' => $this->lessonA->getKey()]);
    $this->questionB = Question::factory()->create(['workspace_id' => $this->workspace->getKey(), 'lesson_id' => $this->lessonB->getKey()]);
    $this->orphan = Question::factory()->create(['workspace_id' => $this->workspace->getKey(), 'lesson_id' => null]);
});

it('keeps a colleague\'s bank question behind a 404 and lists each teacher their own', function (): void {
    Sanctum::actingAs($this->b);

    $this->getJson("/api/v1/manage/bank/questions/{$this->questionA->uuid}")->assertNotFound();
    $this->getJson("/api/v1/manage/bank/questions/{$this->questionB->uuid}")->assertOk();

    $listed = collect($this->getJson('/api/v1/manage/bank/questions')->assertOk()->json('data'))->pluck('uuid');
    expect($listed)->toContain((string) $this->questionB->uuid)
        ->not->toContain((string) $this->questionA->uuid)
        ->not->toContain((string) $this->orphan->uuid);

    Sanctum::actingAs($this->owner);
    expect($this->getJson('/api/v1/manage/bank/questions')->assertOk()->json('meta.total'))->toBe(3);
});

it('refuses a colleague\'s question in an exam, and a question on a colleague\'s lesson', function (): void {
    $exam = Exam::factory()->create(['workspace_id' => $this->workspace->getKey(), 'course_id' => $this->courseB->getKey()]);
    Sanctum::actingAs($this->b);

    $this->putJson("/api/v1/manage/exams/{$exam->uuid}/items", ['items' => [['uuid' => (string) $this->questionA->uuid]]])
        ->assertNotFound();
    $this->putJson("/api/v1/manage/exams/{$exam->uuid}/items", ['items' => [['uuid' => (string) $this->questionB->uuid]]])
        ->assertOk();

    expect($exam->items()->count())->toBe(1);
});

it('reads an order through its course\'s teacher alone', function (): void {
    $orderA = Order::query()->create(['user_id' => $this->owner->getKey(), 'amount_minor' => 100, 'currency' => 'QAR', 'provider' => 'manual', 'status' => 'pending', 'workspace_id' => $this->workspace->getKey(), 'course_id' => $this->courseA->getKey(), 'kind' => 'course']);
    $orderB = Order::query()->create(['user_id' => $this->owner->getKey(), 'amount_minor' => 100, 'currency' => 'QAR', 'provider' => 'manual', 'status' => 'pending', 'workspace_id' => $this->workspace->getKey(), 'course_id' => $this->courseB->getKey(), 'kind' => 'course']);

    Sanctum::actingAs($this->b);
    $this->getJson("/api/v1/orders/{$orderA->uuid}")->assertNotFound();
    $this->getJson("/api/v1/orders/{$orderB->uuid}")->assertOk();

    $listed = collect($this->getJson('/api/v1/orders')->assertOk()->json('data'))->pluck('uuid');
    expect($listed)->toContain((string) $orderB->uuid)->not->toContain((string) $orderA->uuid);
});
