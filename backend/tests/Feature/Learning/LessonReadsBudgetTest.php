<?php

declare(strict_types=1);

use App\Modules\Courses\Models\Lesson;
use App\Modules\Learning\Events\CourseCompleted;
use App\Modules\Learning\Models\Enrollment;
use App\Modules\Learning\Models\LessonProgress;
use App\Modules\Tenancy\Models\Workspace;
use App\Shared\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CurriculumFixtures;

uses(CurriculumFixtures::class);

/*
| The three reads a student pays for on every lesson: the curriculum rail, the
| lesson page itself, and the «تم» press. Each budget is asserted per TABLE, not
| as a total — a total moves for reasons nobody here controls (the permission
| cache, a setting read once per process), while «the sections table is read
| once» is the claim the code actually makes.
*/

/**
 * Every statement `$work` sends, in order.
 *
 * @return array{0: list<string>, 1: mixed}
 */
function lessonReadsStatements(Closure $work): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $result = $work();
    $statements = array_map(fn (array $q): string => $q['query'], DB::getQueryLog());
    DB::disableQueryLog();

    if (getenv('DUMP_QUERIES') !== false) {
        fwrite(STDERR, implode(PHP_EOL, $statements).PHP_EOL.'----'.PHP_EOL);
    }

    return [$statements, $result];
}

/** @param  list<string>  $statements */
function lessonReadsCount(array $statements, string $needle): int
{
    return count(array_filter($statements, fn (string $sql): bool => str_contains($sql, $needle)));
}

/**
 * A student whose `last_workspace_id` names ANOTHER workspace — the shape whose
 * scoped preload empties the course (docs/gotchas/courses.md).
 *
 * @param  array<string, mixed>  $fixture
 */
function lessonReadsStampElsewhere(array $fixture, Workspace $elsewhere): void
{
    $fixture['student']->forceFill(['last_workspace_id' => $elsewhere->getKey()])->save();
}

it('draws the curriculum without reading a single lesson body', function (): void {
    $fixture = $this->curriculumOfSize(10);
    lessonReadsStampElsewhere($fixture, $this->createWorkspaceWithOwner()[0]);

    Sanctum::actingAs($fixture['student']);
    $this->forgetWorkspace();

    $url = '/api/v1/courses/'.$fixture['course']->uuid.'/curriculum';
    $this->getJson($url)->assertOk();

    [$statements, $response] = lessonReadsStatements(fn () => $this->getJson($url)->assertOk());

    $tree = array_values(array_filter(
        $statements,
        fn (string $sql): bool => str_contains($sql, 'from "lessons" inner join "course_sections"'),
    ));

    expect($tree)->toHaveCount(1)
        ->and($tree[0])->not->toContain('"lessons".*')
        ->and($tree[0])->not->toContain('"content"');

    // The positive control: the stamped student still sees the whole tree.
    $rows = 0;
    foreach ($response->json('sections') as $section) {
        foreach ($section['chapters'] as $chapter) {
            $rows += count($chapter['lessons']);
        }
    }
    expect($rows)->toBe(10);
});

it('leaves out the body and nothing else — every other column reads exactly as a full row does', function (): void {
    $fixture = $this->curriculumOfSize(10);
    lessonReadsStampElsewhere($fixture, $this->createWorkspaceWithOwner()[0]);

    Sanctum::actingAs($fixture['student']);
    $this->forgetWorkspace();

    /** @var Enrollment $enrollment */
    $enrollment = Enrollment::query()->withoutWorkspaceScope()->findOrFail($fixture['enrollment']->getKey());
    $lessons = $enrollment->orderedLessons();

    // A column added to `lessons` later must reach this list too: strict mode is
    // off, so a missing one reads as null and flips a gate in silence.
    $expected = array_values(array_diff(Schema::getColumnListing('lessons'), ['content']));
    sort($expected);

    expect($lessons)->toHaveCount(10);

    foreach ($lessons as $lesson) {
        $keys = array_keys($lesson->getAttributes());
        sort($keys);
        expect($keys)->toBe($expected);

        $full = Lesson::query()->withoutWorkspaceScope()->findOrFail($lesson->getKey());
        $fullAttributes = $full->getAttributes();
        unset($fullAttributes['content']);

        expect($lesson->getAttributes())->toEqual($fullAttributes)
            ->and($lesson->relationLoaded('section'))->toBeTrue()
            ->and($lesson->section)->not->toBeNull()
            ->and($lesson->chapter)->not->toBeNull();
    }
});

/**
 * The second lesson of a sequential, paid course, with the first completed —
 * a lesson that walks every branch of the gate and is allowed at the end.
 *
 * @param  array<string, mixed>  $fixture
 */
function lessonReadsOpenableLesson(array $fixture, Workspace $elsewhere): Lesson
{
    lessonReadsStampElsewhere($fixture, $elsewhere);

    $lessons = Lesson::query()->withoutWorkspaceScope()
        ->where('course_id', $fixture['course']->getKey())
        ->orderBy('order')
        ->get();

    app(WorkspaceContext::class)->forWorkspace($fixture['workspace'], function () use ($fixture, $lessons): void {
        LessonProgress::query()->create([
            'workspace_id' => $fixture['workspace']->getKey(),
            'enrollment_id' => $fixture['enrollment']->getKey(),
            'lesson_id' => $lessons[0]->getKey(),
            'status' => 'completed',
            'started_at' => now(),
            'completed_at' => now(),
        ]);
    });

    $target = $lessons[1];
    expect($target->isOpen())->toBeFalse()
        ->and($target->class_session_id)->toBeNull();

    return $target;
}

it('opens a paid lesson asking the audience once and reading section and chapter once', function (): void {
    $fixture = $this->curriculumOfSize(10);
    $lesson = lessonReadsOpenableLesson($fixture, $this->createWorkspaceWithOwner()[0]);

    Sanctum::actingAs($fixture['student']);
    $this->forgetWorkspace();

    $url = '/api/v1/learn/lessons/'.$lesson->uuid;
    $this->getJson($url)->assertOk();
    $this->getJson($url)->assertOk();

    [$statements, $response] = lessonReadsStatements(fn () => $this->getJson($url)->assertOk());

    expect(lessonReadsCount($statements, 'from "lesson_cohort_scopes" where'))->toBe(1)
        ->and(lessonReadsCount($statements, 'from "course_sections" where'))->toBe(1)
        ->and(lessonReadsCount($statements, 'from "course_chapters" where'))->toBe(1)
        // The viewer IS the enrolment's student; nothing needs to fetch them.
        ->and(lessonReadsCount($statements, 'from "users" where'))->toBe(0);

    // And the payload a stamped student gets is still the whole one — a 200
    // with the body means the unscoped parents were the ones read (a scoped
    // copy reads null and answers 404 `not_visible`).
    expect($response->json('can_access'))->toBeTrue()
        ->and($response->json('lesson.content'))->toBe('نصّ')
        ->and($response->json('lesson.course_uuid'))->toBe($fixture['course']->uuid);
});

it('marks a lesson complete reading the enrolment once, and still reports the new percentage', function (): void {
    $fixture = $this->curriculumOfSize(10);
    $lesson = lessonReadsOpenableLesson($fixture, $this->createWorkspaceWithOwner()[0]);

    Sanctum::actingAs($fixture['student']);
    $this->forgetWorkspace();
    $this->getJson('/api/v1/learn/lessons/'.$lesson->uuid)->assertOk();

    $url = '/api/v1/enrollments/'.$fixture['enrollment']->uuid.'/lessons/'.$lesson->uuid.'/complete';

    [$statements, $response] = lessonReadsStatements(fn () => $this->postJson($url)->assertOk());

    expect(lessonReadsCount($statements, 'from "enrollments" where'))->toBe(1)
        ->and(lessonReadsCount($statements, 'from "lesson_progress" where "lesson_progress"."id"'))->toBe(0);

    $stored = Enrollment::query()->withoutWorkspaceScope()->findOrFail($fixture['enrollment']->getKey());

    expect($response->json('status'))->toBe('completed')
        ->and($response->json('course_completed'))->toBeFalse()
        ->and($response->json('progress_pct'))->toBe($stored->progress_pct)
        ->and($stored->progress_pct)->toBeGreaterThan(0);
});

it('still announces the finished course with the completed enrolment on the last press', function (): void {
    Event::fake([CourseCompleted::class]);

    $fixture = $this->curriculumOfSize(10);
    $lesson = lessonReadsOpenableLesson($fixture, $this->createWorkspaceWithOwner()[0]);

    // Everything else countable is already done, so this press finishes it.
    app(WorkspaceContext::class)->forWorkspace($fixture['workspace'], function () use ($fixture, $lesson): void {
        Lesson::query()->withoutWorkspaceScope()
            ->where('course_id', $fixture['course']->getKey())
            ->whereKeyNot($lesson->getKey())
            ->get()
            ->each(fn (Lesson $other) => LessonProgress::query()->withoutWorkspaceScope()->updateOrCreate(
                ['enrollment_id' => $fixture['enrollment']->getKey(), 'lesson_id' => $other->getKey()],
                [
                    'workspace_id' => $fixture['workspace']->getKey(),
                    'status' => 'completed',
                    'started_at' => now(),
                    'completed_at' => now(),
                ],
            ));
    });

    Sanctum::actingAs($fixture['student']);
    $this->forgetWorkspace();

    $this->postJson('/api/v1/enrollments/'.$fixture['enrollment']->uuid.'/lessons/'.$lesson->uuid.'/complete')
        ->assertOk()
        ->assertJsonPath('course_completed', true)
        ->assertJsonPath('progress_pct', 100);

    Event::assertDispatched(
        CourseCompleted::class,
        fn (CourseCompleted $event): bool => $event->enrollment->status === 'completed'
            && $event->enrollment->progress_pct === 100
            && $event->enrollment->completed_at !== null,
    );
});
