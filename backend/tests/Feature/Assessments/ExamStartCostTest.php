<?php

declare(strict_types=1);

use App\Modules\Assessments\Models\Exam;
use App\Modules\Courses\Enums\LessonType;
use App\Modules\Courses\Models\Lesson;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/*
| Opening and starting an exam are the two requests a student's take page makes
| on every load. Three costs grew there without anybody choosing them:
|
| - the exam's lesson is found by `type + reference_id` alone, and the only index
|   carrying those columns leads with `workspace_id`, which the lookup never
|   names — so every open and every start read the whole `lessons` table;
| - starting wrote `attempt_items` one INSERT per question;
| - every load then read those items twice and re-selected `draft_answers` off
|   an attempt it had just loaded.
*/

/** A published exam of `$count` questions with no course behind it. */
function examStartCostExam(int $workspaceId, int $count): Exam
{
    $exam = Exam::create([
        'workspace_id' => $workspaceId,
        'uuid' => Str::uuid(),
        'course_id' => null,
        'title' => 'Cost Exam',
        'duration_minutes' => 30,
        'passing_score' => 50,
        'max_attempts' => 3,
        'status' => 'published',
    ]);

    foreach (range(1, $count) as $index) {
        bankQuestion($exam->workspace, $exam, ['content' => "سؤال التكلفة {$index}؟"]);
    }

    return $exam;
}

it('finds an exam\'s lesson through the reference index, never a table scan', function (): void {
    $plans = sqlitePlansOn('lessons', fn () => Lesson::query()->withoutWorkspaceScope()
        ->referencing(LessonType::Exam->value, 1)
        ->first());

    expect($plans)->not->toBeEmpty();

    foreach ($plans as $plan) {
        expect($plan)->toContain('USING INDEX lessons_reference_type_index')
            ->not->toContain('SCAN lessons');
    }
});

it('drops the lesson reference index on rollback and adds it back, idempotently', function (): void {
    $migration = require app_path('Modules/Courses/Database/Migrations/2026_12_10_000200_index_lessons_by_reference.php');

    expect(Schema::hasIndex('lessons', 'lessons_reference_type_index'))->toBeTrue();

    $migration->down();
    $migration->down();
    expect(Schema::hasIndex('lessons', 'lessons_reference_type_index'))->toBeFalse();

    $migration->up();
    $migration->up();
    expect(Schema::hasIndex('lessons', 'lessons_reference_type_index'))->toBeTrue();
});

it('starts an exam at a cost that does not grow with its questions', function (): void {
    [$workspace] = $this->createWorkspaceWithOwner();
    $student = $this->addWorkspaceMember($workspace, 'student');

    $warmUp = examStartCostExam($workspace->id, 2);
    $small = examStartCostExam($workspace->id, 3);
    $large = examStartCostExam($workspace->id, 15);

    Sanctum::actingAs($student);

    // Warm-up: the permission cache is filled by the first request.
    $this->postJson("/api/v1/exams/{$warmUp->uuid}/attempts")->assertCreated();

    [$smallCount] = countingQueries(fn () => $this->postJson("/api/v1/exams/{$small->uuid}/attempts")
        ->assertCreated()
        ->assertJsonCount(3, 'questions'));

    [$largeCount] = countingQueries(fn () => $this->postJson("/api/v1/exams/{$large->uuid}/attempts")
        ->assertCreated()
        ->assertJsonCount(15, 'questions'));

    expect($largeCount)->toBe($smallCount);

    // Every question is frozen, with its snapshot and its workspace.
    $items = DB::table('attempt_items')
        ->join('exam_attempts', 'exam_attempts.id', '=', 'attempt_items.attempt_id')
        ->where('exam_attempts.exam_id', $large->id)
        ->get(['attempt_items.*']);

    expect($items)->toHaveCount(15);

    foreach ($items as $item) {
        expect($item->workspace_id)->toBe($workspace->id)
            ->and($item->created_at)->not->toBeNull()
            ->and($item->updated_at)->not->toBeNull()
            ->and(json_decode($item->snapshot, true))->toBeArray()->toHaveKey('options');
    }

    expect($items->pluck('order')->map(fn ($o) => (int) $o)->all())->toBe(range(1, 15));
});

it('reads the frozen items once and the draft off the loaded attempt on a resume', function (): void {
    [$workspace] = $this->createWorkspaceWithOwner();
    $student = $this->addWorkspaceMember($workspace, 'student');
    $exam = examStartCostExam($workspace->id, 4);

    Sanctum::actingAs($student);

    $first = $this->postJson("/api/v1/exams/{$exam->uuid}/attempts")->assertCreated();
    $questionId = (int) $first->json('questions.0.id');

    $this->putJson('/api/v1/attempts/'.$first->json('attempt.uuid').'/answers', [
        'answers' => [['question_id' => $questionId, 'selected_option_ids' => []]],
    ])->assertOk();

    DB::enableQueryLog();
    DB::flushQueryLog();

    $resume = $this->postJson("/api/v1/exams/{$exam->uuid}/attempts")->assertCreated();

    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    expect($resume->json('attempt.uuid'))->toBe($first->json('attempt.uuid'))
        ->and($resume->json('questions'))->toHaveCount(4)
        ->and($resume->json('questions.*.id'))->toBe($first->json('questions.*.id'))
        ->and($resume->json('attempt.draft_answers'))->toBe([
            ['question_id' => $questionId, 'selected_option_ids' => [], 'answer_text' => null],
        ]);

    $itemReads = array_filter($queries, fn (string $sql): bool => str_starts_with(strtolower($sql), 'select')
        && str_contains($sql, 'from "attempt_items"'));
    $draftReads = array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'select "draft_answers"'));

    expect($itemReads)->toHaveCount(1)
        ->and($draftReads)->toBeEmpty();
});
