<?php

declare(strict_types=1);

use App\Modules\Assessments\Models\Attempt;
use App\Modules\Assessments\Models\Exam;
use App\Modules\Assessments\Models\QuestionOption;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/*
| Submitting an auto-marked paper used to read its frozen items twice: once to
| mark it, and again in `FinalizeAttempt` only to add up two columns the marking
| loop had just added up — together with every answer it had just written. The
| totals now travel from `GradeAttempt` to `FinalizeAttempt` on that branch; the
| essay paths (`GradeEssayAnswer`, `ReviseGrade`) still re-read, because there
| the totals really did change.
*/

it('reads the frozen items once when an auto-marked paper is submitted, and scores it the same', function (): void {
    [$workspace] = $this->createWorkspaceWithOwner();
    $student = $this->addWorkspaceMember($workspace, 'student');

    $exam = Exam::create([
        'workspace_id' => $workspace->id,
        'uuid' => Str::uuid(),
        'course_id' => null,
        'title' => 'Submit Cost Exam',
        'duration_minutes' => 30,
        'passing_score' => 50,
        'max_attempts' => 3,
        'status' => 'published',
    ]);

    $right = [];

    foreach ([1, 2, 3, 4] as $index) {
        $question = bankQuestion($workspace, $exam, [
            'content' => "سؤال التسليم {$index}؟",
            'points' => $index,
        ]);

        $right[$question->getKey()] = QuestionOption::create([
            'workspace_id' => $workspace->id,
            'question_id' => $question->getKey(),
            'content' => 'صح',
            'is_correct' => true,
            'order' => 1,
        ])->getKey();

        QuestionOption::create([
            'workspace_id' => $workspace->id,
            'question_id' => $question->getKey(),
            'content' => 'خطأ',
            'is_correct' => false,
            'order' => 2,
        ]);
    }

    Sanctum::actingAs($student);

    $uuid = $this->postJson("/api/v1/exams/{$exam->uuid}/attempts")->assertCreated()->json('attempt.uuid');

    // Right on the questions worth 1 and 4 (5 of 10 points), blank on the rest.
    $questionIds = array_keys($right);
    $answers = [
        ['question_id' => $questionIds[0], 'selected_option_ids' => [$right[$questionIds[0]]]],
        ['question_id' => $questionIds[3], 'selected_option_ids' => [$right[$questionIds[3]]]],
    ];

    DB::enableQueryLog();
    DB::flushQueryLog();

    $this->postJson("/api/v1/attempts/{$uuid}/submit", ['answers' => $answers])->assertOk();

    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    $itemReads = array_filter($queries, fn (string $sql): bool => str_starts_with(strtolower($sql), 'select')
        && str_contains($sql, 'from "attempt_items"'));
    $ownAnswerReads = array_filter($queries, fn (string $sql): bool => str_starts_with(strtolower($sql), 'select')
        && str_contains($sql, 'from "exam_answers" where "exam_answers"."attempt_id"'));

    expect($itemReads)->toHaveCount(1)
        ->and($ownAnswerReads)->toBeEmpty();

    $attempt = Attempt::query()->withoutWorkspaceScope()->where('uuid', $uuid)->firstOrFail();

    expect($attempt->status)->toBe(Attempt::STATUS_GRADED)
        ->and((float) $attempt->score)->toBe(50.0)
        ->and((bool) $attempt->passed)->toBeTrue()
        ->and($attempt->finalized_at)->not->toBeNull();
});
