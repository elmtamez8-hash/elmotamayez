<?php

declare(strict_types=1);

use App\Modules\Courses\Enums\ContentStatus;
use App\Modules\Courses\Events\CourseStructureChanged;
use App\Modules\Courses\Models\Chapter;
use App\Modules\Courses\Models\Course;
use App\Modules\Courses\Models\Lesson;
use App\Modules\Courses\Models\Section;
use App\Modules\Learning\Actions\ResetProgress;
use App\Modules\Learning\Events\CourseCompleted;
use App\Modules\Learning\Listeners\ResyncCourseProgress;
use App\Modules\Learning\Models\Enrollment;
use App\Modules\Learning\Models\LessonProgress;
use App\Modules\Learning\Models\ProgressHistory;
use App\Modules\Learning\Support\CourseProgress;
use App\Modules\Tenancy\Models\Workspace;
use App\Shared\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/*
| The two progress WRITES that walked their rows one statement at a time:
| `ResyncCourseProgress` (one COUNT per enrolment on every tree edit) and
| `ResetProgress` (one UPDATE and one INSERT per lesson reset). Each budget is
| asserted as «the same number of queries for a small set and a large one», so
| a per-row query anywhere in the walk fails it.
*/

/**
 * @return array{course: Course, lessons: list<Lesson>}
 */
function progressBudgetCourse(int $workspaceId, int $lessonCount): array
{
    $course = Course::factory()->create([
        'workspace_id' => $workspaceId,
        'status' => 'published',
        'price_minor' => 0,
    ]);

    $section = Section::create([
        'workspace_id' => $workspaceId,
        'course_id' => $course->id,
        'title' => 'Section',
        'status' => ContentStatus::Published,
        'order' => 1,
    ]);

    $chapter = Chapter::create([
        'workspace_id' => $workspaceId,
        'course_id' => $course->id,
        'section_id' => $section->id,
        'title' => 'Chapter',
        'status' => ContentStatus::Published,
        'order' => 1,
    ]);

    $lessons = [];

    for ($i = 1; $i <= $lessonCount; $i++) {
        $lessons[] = Lesson::create([
            'workspace_id' => $workspaceId,
            'course_id' => $course->id,
            'section_id' => $section->id,
            'chapter_id' => $chapter->id,
            'uuid' => Str::uuid(),
            'title' => "Lesson {$i}",
            'type' => 'article',
            'status' => ContentStatus::Published,
            'content' => "Content {$i}",
            'order' => $i,
        ]);
    }

    return ['course' => $course->fresh(), 'lessons' => $lessons];
}

/**
 * @param  list<Lesson>  $completed
 */
function progressBudgetEnrollment(Workspace $workspace, Course $course, array $completed, int $pct, string $status = 'active'): Enrollment
{
    $student = test()->addWorkspaceMember($workspace, 'student');

    $enrollment = Enrollment::create([
        'workspace_id' => $workspace->id,
        'uuid' => Str::uuid(),
        'course_id' => $course->id,
        'student_user_id' => $student->id,
        'status' => $status,
        'progress_pct' => $pct,
        'enrolled_at' => now(),
    ]);

    foreach ($completed as $lesson) {
        LessonProgress::create([
            'workspace_id' => $workspace->id,
            'enrollment_id' => $enrollment->id,
            'lesson_id' => $lesson->id,
            'status' => 'completed',
            'started_at' => now(),
            'completed_at' => now(),
        ]);
    }

    return $enrollment;
}

function progressBudgetQueries(Closure $work): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $work();
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $count;
}

beforeEach(function (): void {
    [$this->workspace] = $this->createWorkspaceWithOwner();
});

it('resyncs a course of eight students in the same number of queries as a course of two', function (): void {
    $resync = function (int $students): int {
        ['course' => $course, 'lessons' => $lessons] = progressBudgetCourse($this->workspace->id, 3);

        // Stored percentage already right (1 of 3), so no UPDATE fires and
        // the count is the walk alone.
        for ($i = 0; $i < $students; $i++) {
            progressBudgetEnrollment($this->workspace, $course, [$lessons[0]], 33);
        }

        return progressBudgetQueries(fn () => app(ResyncCourseProgress::class)->handle(new CourseStructureChanged($course)));
    };

    expect($resync(8))->toBe($resync(2));
});

it('still writes each student their own percentage and completes only the one who finished', function (): void {
    Event::fake([CourseCompleted::class]);

    ['course' => $course, 'lessons' => $lessons] = progressBudgetCourse($this->workspace->id, 3);

    $none = progressBudgetEnrollment($this->workspace, $course, [], 50);
    $one = progressBudgetEnrollment($this->workspace, $course, [$lessons[0]], 0);
    $two = progressBudgetEnrollment($this->workspace, $course, [$lessons[0], $lessons[1]], 0);
    $all = progressBudgetEnrollment($this->workspace, $course, $lessons, 0);
    $past = progressBudgetEnrollment($this->workspace, $course, $lessons, 100, 'completed');
    $cancelled = progressBudgetEnrollment($this->workspace, $course, $lessons, 10, 'cancelled');

    // A completion on a lesson that left the countable set must not count.
    $lessons[2]->update(['status' => ContentStatus::Archived]);

    app(ResyncCourseProgress::class)->handle(new CourseStructureChanged($course));

    expect($none->refresh()->progress_pct)->toBe(0)
        ->and($one->refresh()->progress_pct)->toBe(50)
        ->and($two->refresh()->progress_pct)->toBe(100)
        ->and($two->status)->toBe('completed')
        ->and($all->refresh()->progress_pct)->toBe(100)
        ->and($all->status)->toBe('completed')
        ->and($past->refresh()->status)->toBe('completed')
        ->and($cancelled->refresh()->progress_pct)->toBe(10)
        ->and($cancelled->status)->toBe('cancelled');

    Event::assertDispatchedTimes(CourseCompleted::class, 2);
});

it('counts a chunk\'s completions even when the worker carries ANOTHER workspace\'s context', function (): void {
    // A queue worker may still hold a previous job's workspace. Under that
    // scope a grouped count without the bypass finds no progress at all and
    // would write everybody down to zero — `completed()` reads through
    // `Enrollment::progress()`, which carries the same bypass.
    ['course' => $course, 'lessons' => $lessons] = progressBudgetCourse($this->workspace->id, 2);
    $one = progressBudgetEnrollment($this->workspace, $course, [$lessons[0]], 0);
    $none = progressBudgetEnrollment($this->workspace, $course, [], 0);

    [$elsewhere] = $this->createWorkspaceWithOwner();

    $counts = app(WorkspaceContext::class)->forWorkspace(
        $elsewhere,
        fn () => CourseProgress::completedFor($course, [$one->id, $none->id]),
    );

    expect($counts)->toBe([$one->id => 1]);
});

it('resets six lessons in the same number of queries as two', function (): void {
    $reset = function (int $lessonCount): int {
        ['course' => $course, 'lessons' => $lessons] = progressBudgetCourse($this->workspace->id, $lessonCount);
        $enrollment = progressBudgetEnrollment($this->workspace, $course, $lessons, 100, 'completed');

        return progressBudgetQueries(fn () => app(ResetProgress::class)->handle($enrollment->fresh(), null));
    };

    expect($reset(6))->toBe($reset(2));
});

it('keeps one audit row per reset lesson, stamped with that row\'s workspace and the scope', function (): void {
    ['course' => $course, 'lessons' => $lessons] = progressBudgetCourse($this->workspace->id, 3);
    $enrollment = progressBudgetEnrollment($this->workspace, $course, $lessons, 100, 'completed');

    $this->travelTo(now()->startOfSecond());

    expect(app(ResetProgress::class)->handle($enrollment->fresh(), null))->toBe(3);

    $rows = LessonProgress::query()->where('enrollment_id', $enrollment->id)->get();
    expect($rows->pluck('status')->unique()->all())->toBe(['in_progress'])
        ->and($rows->pluck('completed_at')->filter()->all())->toBe([]);

    $history = ProgressHistory::query()->whereIn('lesson_progress_id', $rows->modelKeys())->get();
    expect($history)->toHaveCount(3)
        ->and($history->pluck('lesson_progress_id')->sort()->values()->all())->toBe($rows->modelKeys())
        ->and($history->pluck('workspace_id')->unique()->all())->toBe([$this->workspace->id])
        ->and($history->pluck('event')->unique()->all())->toBe(['reset'])
        ->and($history->first()->payload)->toEqual(['reset_at' => now()->toIso8601String(), 'scope' => 'course'])
        ->and($history->first()->created_at?->equalTo(now()))->toBeTrue();

    expect($enrollment->refresh()->status)->toBe('active');

    // One lesson: the scope says so.
    LessonProgress::query()->whereKey($rows->first()->id)->update(['status' => 'completed', 'completed_at' => now()]);
    expect(app(ResetProgress::class)->handle($enrollment->fresh(), $rows->first()->lesson_id))->toBe(1);
    expect(ProgressHistory::query()->where('lesson_progress_id', $rows->first()->id)->latest('id')->first()?->payload['scope'])->toBe('lesson');
});
