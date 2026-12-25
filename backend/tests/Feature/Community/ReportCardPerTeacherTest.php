<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Assessments\Models\Exam;
use App\Modules\Community\Jobs\BuildReportCardsJob;
use App\Modules\Community\Jobs\RenderReportCardJob;
use App\Modules\Community\Models\AssistantAssignment;
use App\Modules\Community\Models\GradingScheme;
use App\Modules\Community\Models\PeriodicReview;
use App\Modules\Community\Models\ReportCard;
use App\Modules\Community\Models\ReportCardSegment;
use App\Modules\Courses\Models\Course;
use App\Modules\LiveSessions\Enums\AttendanceStatus;
use App\Modules\Tenancy\Support\Permissions;
use App\Modules\Tenancy\Support\Roles;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;

/*
| Owner decision 2026-12-25: in an academy where several teach, each teacher's
| part of the report is graded by that teacher's own weights.
*/

beforeEach(function (): void {
    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($this->workspace, $this->owner);
    [$this->a, $this->courseA] = $this->addTeacher($this->workspace);
    [$this->b, $this->courseB] = $this->addTeacher($this->workspace);
    $this->student = User::factory()->create();

    $this->as = function (User $reader): void {
        app()->forgetScopedInstances();
        Sanctum::actingAs($reader);
        $this->setCurrentWorkspace($this->workspace, $reader);
    };

    $this->weigh = function (User $by, int $exams, int $attendance, int $participation = 0) {
        ($this->as)($by);

        return $this->postJson('/api/v1/manage/grading-schemes', [
            'period_start' => '2026-08-01', 'period_end' => '2026-08-31',
            'weights' => ['exams' => $exams, 'homework' => 0, 'attendance' => $attendance, 'participation' => $participation],
        ]);
    };

    // An exam of one course: 80 with A, 40 with B. One of A's two sessions missed.
    $exam = function (Course $course, float $score): void {
        $attempt = periodAttempt($this->workspace, $this->student, $score, 100);
        Exam::query()->withoutWorkspaceScope()->whereKey($attempt->exam_id)->update(['course_id' => $course->getKey()]);
    };
    periodEnrollment($this->workspace, $this->courseA, $this->student);
    periodEnrollment($this->workspace, $this->courseB, $this->student);
    $exam($this->courseA, 80);
    $exam($this->courseB, 40);
    periodSession($this->workspace, $this->courseA, $this->student, AttendanceStatus::Present);
    periodSession($this->workspace, $this->courseA, $this->student, AttendanceStatus::Absent);
    periodSession($this->workspace, $this->courseB, $this->student, AttendanceStatus::Present);

    $this->build = function (): void {
        Queue::fake([RenderReportCardJob::class]);
        app()->call([new BuildReportCardsJob('2026-08-01', '2026-08-31'), 'handle']);
    };
    $this->part = fn (User $teacher): ?ReportCardSegment => ReportCardSegment::query()->withoutGlobalScopes()
        ->where('teacher_user_id', $teacher->getKey())->first();
});

it('grades each teacher\'s part by their own weights and their own marks', function (): void {
    ($this->weigh)($this->a, 50, 50)->assertCreated();
    ($this->weigh)($this->b, 100, 0)->assertCreated();
    ($this->build)();

    // A: 80 × 50% + 50 × 50% = 65. B: 40. Overall is the mean of the two.
    expect(($this->part)($this->a)->segment_pct)->toBe(65.0)
        ->and(($this->part)($this->b)->segment_pct)->toBe(40.0)
        ->and(($this->part)($this->owner))->toBeNull()
        ->and(ReportCard::query()->sole()->overall_pct)->toBe(52.5);
});

it('falls back to the academy\'s weights for a teacher who set none', function (): void {
    ($this->weigh)($this->owner, 100, 0)->assertCreated();
    ($this->weigh)($this->a, 0, 100)->assertCreated();
    ($this->build)();

    expect(($this->part)($this->a)->segment_pct)->toBe(50.0)
        ->and(($this->part)($this->b)->segment_pct)->toBe(40.0);
});

it('reads participation from the review of that teacher only', function (): void {
    foreach ([[$this->a, 5], [$this->b, 1]] as [$author, $mark]) {
        PeriodicReview::factory()->create([
            'workspace_id' => $this->workspace->getKey(), 'student_user_id' => $this->student->getKey(),
            'teacher_user_id' => $author->getKey(), 'participation' => $mark, 'published_at' => now(),
            'period_start' => '2026-08-01', 'period_end' => '2026-08-31',
        ]);
    }
    ($this->weigh)($this->owner, 0, 0, 100)->assertCreated();
    ($this->build)();

    expect(($this->part)($this->a)->segment_pct)->toBe(100.0)
        ->and(($this->part)($this->b)->segment_pct)->toBe(20.0);
});

it('shows a teacher their own part and weights, never the colleague\'s', function (): void {
    ($this->weigh)($this->a, 50, 50)->assertCreated();
    ($this->weigh)($this->b, 100, 0)->assertCreated();
    ($this->build)();

    ($this->as)($this->a);
    expect($this->getJson('/api/v1/manage/report-card-segments')->assertOk()->json('*.segment_pct'))->toEqual([65])
        ->and($this->getJson('/api/v1/manage/grading-schemes')->assertOk()->json('*.teacher_name'))->toBe([$this->a->name]);

    ($this->as)($this->owner);
    expect($this->getJson('/api/v1/manage/report-card-segments')->assertOk()->json())->toHaveCount(2);
});

it('lets an assistant on all of a teacher\'s courses set that teacher\'s weights, and one on some of them set nothing', function (): void {
    $second = Course::factory()->create(['workspace_id' => $this->workspace->getKey(), 'teacher_user_id' => $this->a->getKey()]);
    $assistant = $this->addWorkspaceMember($this->workspace, Roles::ASSISTANT_TEACHER);
    $assignment = AssistantAssignment::factory()->create([
        'workspace_id' => $this->workspace->getKey(), 'assistant_user_id' => $assistant->getKey(),
    ]);
    $assignment->forceFill(['teacher_user_id' => $this->a->getKey()])->save();
    $assistant->givePermissionTo(Permissions::REVIEWS_PERIODIC_MANAGE);

    ($this->weigh)($assistant, 100, 0)->assertCreated();
    expect(GradingScheme::query()->withoutGlobalScopes()->sole()->teacher_user_id)->toBe((int) $this->a->getKey());

    $assignment->scopes()->create(['course_id' => $second->getKey()]);
    ($this->weigh)($assistant, 0, 100)->assertUnprocessable();
});
