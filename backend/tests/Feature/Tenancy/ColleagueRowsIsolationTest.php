<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Assessments\Actions\ImportQuestions;
use App\Modules\Assessments\Enums\DuplicatePolicy;
use App\Modules\Assessments\Jobs\ImportQuestionsJob;
use App\Modules\Assessments\Models\Assignment;
use App\Modules\Assessments\Models\Concept;
use App\Modules\Assessments\Models\Question;
use App\Modules\Assessments\Models\QuestionImport;
use App\Modules\CMS\Models\Article;
use App\Modules\Community\Models\GradingScheme;
use App\Modules\Community\Models\PeriodicReview;
use App\Modules\Courses\Models\Course;
use App\Modules\Courses\Models\Lesson;
use App\Modules\LiveSessions\Models\FreezePeriod;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

/*
| Spec 043 — two teachers of one academy, and the doors that asked the permission
| alone. Every refusal is paired with the reader who must still get in, so a door
| shut to everybody cannot pass for a door shut to a colleague.
*/

beforeEach(function (): void {
    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($this->workspace, $this->owner);

    [$this->a, $this->courseA] = $this->addTeacher($this->workspace);
    [$this->b, $this->courseB] = $this->addTeacher($this->workspace);

    $this->studentA = User::factory()->create();
    $this->shared = User::factory()->create();
    $this->createEnrollment($this->workspace, $this->courseA, $this->studentA);
    $this->createEnrollment($this->workspace, $this->courseA, $this->shared);
    $this->createEnrollment($this->workspace, $this->courseB, $this->shared);

    $this->as = function (User $reader): void {
        Sanctum::actingAs($reader);
        $this->setCurrentWorkspace($this->workspace, $reader);
    };
});

it('keeps the work of the whole academy with its owner', function (): void {
    $window = ['starts_on' => now()->addDay()->toDateString(), 'ends_on' => now()->addDays(5)->toDateString()];

    ($this->as)($this->a);
    $this->getJson('/api/v1/manage/gamification/rewards')->assertForbidden();
    $this->getJson('/api/v1/manage/gamification/redemptions')->assertForbidden();
    $this->getJson('/api/v1/certificate-designs')->assertForbidden();
    $this->postJson('/api/v1/manage/billing/exam-mode', $window)->assertForbidden();
    $this->deleteJson('/api/v1/manage/billing/exam-mode')->assertForbidden();

    ($this->as)($this->owner);
    $this->getJson('/api/v1/manage/gamification/rewards')->assertOk();
    $this->getJson('/api/v1/manage/gamification/redemptions')->assertOk();
    $this->getJson('/api/v1/certificate-designs')->assertOk();
    $this->postJson('/api/v1/manage/billing/exam-mode', $window)->assertCreated();
});

it('gives each teacher the articles and the concepts they wrote', function (): void {
    $article = Article::factory()->create(['workspace_id' => $this->workspace->getKey(), 'author_id' => $this->a->getKey()]);
    $concept = Concept::factory()->create(['workspace_id' => $this->workspace->getKey(), 'created_by' => $this->a->getKey()]);

    ($this->as)($this->b);
    expect($this->getJson('/api/v1/manage/articles')->assertOk()->json('data'))->toBe([]);
    $this->getJson("/api/v1/manage/articles/{$article->uuid}")->assertForbidden();
    $this->patchJson("/api/v1/manage/bank/concepts/{$concept->uuid}", ['name' => 'renamed'])->assertForbidden();

    foreach ([$this->a, $this->owner] as $reader) {
        ($this->as)($reader);
        expect($this->getJson('/api/v1/manage/articles')->assertOk()->json('data'))->toHaveCount(1);
        $this->getJson("/api/v1/manage/articles/{$article->uuid}")->assertOk();
        $this->patchJson("/api/v1/manage/bank/concepts/{$concept->uuid}", ['name' => 'name '.$reader->getKey()])->assertOk();
    }
});

it('lets two teachers review one student without touching each other', function (): void {
    $review = fn (int $mark): array => [
        'student_uuid' => $this->shared->uuid,
        'period_start' => '2026-11-01',
        'period_end' => '2026-11-30',
        'commitment' => $mark, 'participation' => $mark, 'homework' => $mark, 'improvement' => $mark,
        'note' => 'note '.$mark,
    ];

    ($this->as)($this->a);
    $first = $this->postJson('/api/v1/manage/periodic-reviews', $review(2))->assertCreated()->json('uuid');

    ($this->as)($this->b);
    $this->postJson('/api/v1/manage/periodic-reviews', $review(5))->assertCreated();
    $this->postJson("/api/v1/manage/periodic-reviews/{$first}/publish")->assertNotFound();
    expect(collect($this->getJson("/api/v1/manage/students/{$this->shared->uuid}/reviews")->assertOk()->json())->flatten()->implode(' '))
        ->toContain('note 5')->not->toContain('note 2');

    // Their own draft is still one draft, edited in place.
    $this->postJson('/api/v1/manage/periodic-reviews', $review(4))->assertOk();

    expect(PeriodicReview::query()->where('teacher_user_id', $this->a->getKey())->value('note'))->toBe('note 2')
        ->and(PeriodicReview::query()->count())->toBe(2);
});

it('lists the weights and the freezes that concern the reader', function (): void {
    foreach ([GradingScheme::ALL_COURSES, $this->courseA->getKey(), $this->courseB->getKey()] as $course) {
        GradingScheme::query()->forceCreate([
            'workspace_id' => $this->workspace->getKey(), 'course_id' => $course,
            'period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'weights' => ['exams' => 100],
        ]);
    }
    foreach ([null, $this->studentA->getKey(), $this->shared->getKey()] as $student) {
        FreezePeriod::query()->forceCreate([
            'workspace_id' => $this->workspace->getKey(), 'student_user_id' => $student,
            'starts_on' => now()->addDay()->toDateString(), 'ends_on' => now()->addDays(2)->toDateString(),
            'created_by' => $this->owner->getKey(),
        ]);
    }

    ($this->as)($this->b);
    expect(collect($this->getJson('/api/v1/manage/grading-schemes')->assertOk()->json())->pluck('course_id')->sort()->values()->all())
        ->toBe([GradingScheme::ALL_COURSES, $this->courseB->getKey()]);
    expect($this->getJson('/api/v1/freeze-periods')->assertOk()->json('data'))->toHaveCount(2);

    ($this->as)($this->owner);
    expect($this->getJson('/api/v1/manage/grading-schemes')->assertOk()->json())->toHaveCount(3)
        ->and($this->getJson('/api/v1/freeze-periods')->assertOk()->json('data'))->toHaveCount(3);
});

it('extends a deadline for the teacher\'s own students only', function (): void {
    $assignment = Assignment::factory()->create(['workspace_id' => $this->workspace->getKey(), 'course_id' => $this->courseB->getKey()]);
    $body = fn (User $student): array => ['student_uuid' => $student->uuid, 'until' => now()->addDays(3)->toIso8601String()];

    ($this->as)($this->b);
    $this->postJson("/api/v1/manage/assignments/{$assignment->uuid}/extensions", $body($this->studentA))->assertNotFound();
    $this->postJson("/api/v1/manage/assignments/{$assignment->uuid}/extensions", $body($this->shared))->assertSuccessful();
});

it('imports a file into a course of the uploader\'s own, and each row into the lesson it names', function (): void {
    Storage::fake(config('filesystems.default'));
    Queue::fake([ImportQuestionsJob::class]);

    $lesson = fn (Course $course, string $title): Lesson => Lesson::factory()->create([
        'workspace_id' => $this->workspace->getKey(), 'course_id' => $course->getKey(), 'title' => $title,
    ]);
    $lessonA = $lesson($this->courseA, 'الدرس الأول');
    $lessonB = $lesson($this->courseB, 'الدرس الأول');
    // The colleague already has this very text: the report must not say so.
    Question::factory()->create(['workspace_id' => $this->workspace->getKey(), 'lesson_id' => $lessonA->getKey(), 'content' => 'two plus two']);

    $rows = implode("\n", [
        'content,concept,difficulty,bloom_level,options,correct,lesson',
        'two plus two,sums,easy,remember,3|4,2, الدرس  الاول',
        'two plus three,sums,easy,remember,5|4,1,',
        'two plus four,sums,easy,remember,6|4,1,درس غير موجود',
    ]);
    $upload = fn (?string $course) => $this->post('/api/v1/manage/bank/imports', array_filter([
        'file' => UploadedFile::fake()->createWithContent('q.csv', $rows),
        'duplicate_policy' => DuplicatePolicy::Skip->value,
        'course_id' => $course,
    ]), ['Accept' => 'application/json']);

    ($this->as)($this->b);
    $upload(null)->assertUnprocessable()->assertJsonValidationErrors('course_id');
    $upload((string) $this->courseA->uuid)->assertNotFound();
    $uuid = $upload((string) $this->courseB->uuid)->assertAccepted()->json('data.uuid');

    $import = app(ImportQuestions::class)->handle(QuestionImport::query()->where('uuid', $uuid)->firstOrFail());
    expect($import->failure_reason)->toBeNull()
        ->and($import->imported_count)->toBe(3)
        ->and(Question::query()->where('course_id', $this->courseB->getKey())->orderBy('id')->pluck('lesson_id')->all())
        ->toBe([$lessonB->getKey(), null, null])
        // The unknown name is reported; the empty one is not a problem.
        ->and(collect($import->report)->pluck('line')->all())->toBe([4]);

    // The whole file is on the uploader's own screen, and none of it on the colleague's.
    expect($this->getJson('/api/v1/manage/bank/questions')->assertOk()->json('meta.total'))->toBe(3)
        ->and($this->getJson('/api/v1/manage/bank/questions?loose=1')->assertOk()->json('meta.total'))->toBe(2);

    ($this->as)($this->a);
    expect($this->getJson('/api/v1/manage/bank/questions')->assertOk()->json('meta.total'))->toBe(1);
    expect($this->getJson('/api/v1/manage/bank/imports')->assertOk()->json('data'))->toBe([]);
    $this->getJson("/api/v1/manage/bank/imports/{$uuid}")->assertNotFound();

    ($this->as)($this->owner);
    $this->getJson("/api/v1/manage/bank/imports/{$uuid}")->assertOk();
    $upload(null)->assertAccepted();
});

it('ties many questions to one lesson, or none of them', function (): void {
    $question = fn (Course $course): Question => Question::factory()->create([
        'workspace_id' => $this->workspace->getKey(), 'course_id' => $course->getKey(),
    ]);
    [$one, $two, $far] = [$question($this->courseB), $question($this->courseB), $question($this->courseA)];
    $lessonA = Lesson::factory()->create(['workspace_id' => $this->workspace->getKey(), 'course_id' => $this->courseA->getKey()]);
    $lessonB = Lesson::factory()->create(['workspace_id' => $this->workspace->getKey(), 'course_id' => $this->courseB->getKey()]);

    $place = fn (array $questions, Course $course, ?Lesson $lesson) => $this->putJson('/api/v1/manage/bank/questions/placement', [
        'questions' => array_map(fn (Question $row): string => (string) $row->uuid, $questions),
        'course_id' => (string) $course->uuid,
        'lesson_id' => $lesson === null ? null : (string) $lesson->uuid,
    ]);

    ($this->as)($this->b);
    $place([$one, $far], $this->courseB, $lessonB)->assertNotFound();
    $place([$one], $this->courseA, $lessonA)->assertNotFound();
    $place([$one], $this->courseB, $lessonA)->assertUnprocessable();
    expect($one->refresh()->lesson_id)->toBeNull();

    $place([$one, $two], $this->courseB, $lessonB)->assertOk()->assertJsonPath('data.placed', 2);
    expect([$one->refresh()->lesson_id, $two->refresh()->lesson_id])->toBe([$lessonB->getKey(), $lessonB->getKey()]);
});
