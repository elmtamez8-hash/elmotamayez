<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Assessments\Events\AssignmentSubmitted;
use App\Modules\Assessments\Models\Assignment;
use App\Modules\Assessments\Models\Submission;
use App\Modules\Community\Models\AssistantAssignment;
use App\Modules\Courses\Actions\TransferCourse;
use App\Modules\Courses\Models\Course;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\LiveSessions\Models\PrivateSessionRequest;
use App\Modules\Marketplace\Models\TeacherProfile;
use App\Modules\Notifications\Listeners\NotifyTeacherAssignmentSubmitted;
use App\Modules\Tenancy\Support\Roles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
| Spec 043 · US5 — the owner hands a course to another teacher, once nothing on it
| still waits on the first one.
*/

beforeEach(function (): void {
    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($this->workspace, $this->owner);
    [$this->a, $this->course] = $this->addTeacher($this->workspace);
    [$this->b] = $this->addTeacher($this->workspace);
    foreach ([$this->a, $this->b] as $teacher) {
        TeacherProfile::factory()->create(['workspace_id' => $this->workspace->getKey(), 'user_id' => $teacher->getKey()]);
    }
    $this->profileOf = fn (User $teacher): int => (int) DB::table('teacher_profiles')->where('user_id', $teacher->getKey())->value('id');

    $this->as = function (User $reader): void {
        app()->forgetScopedInstances();
        Sanctum::actingAs($reader);
        $this->setCurrentWorkspace($this->workspace, $reader);
    };
    $this->move = function (User $by, User $to) {
        ($this->as)($by);

        return $this->postJson("/api/v1/courses/{$this->course->uuid}/transfer", ['teacher' => (string) $to->uuid]);
    };
    $this->session = fn (array $attrs) => ClassSession::factory()->create([
        'workspace_id' => $this->workspace->getKey(), 'course_id' => $this->course->getKey(),
        'teacher_profile_id' => ($this->profileOf)($this->a), ...$attrs,
    ]);
});

it('hands the course over: the new teacher opens it, the old one no longer can', function (): void {
    ($this->move)($this->owner, $this->b)->assertOk()->assertJsonPath('teacher.uuid', (string) $this->b->uuid);

    expect($this->course->refresh()->teacher_user_id)->toBe((int) $this->b->getKey())
        ->and($this->course->teacher_profile_id)->toBe(($this->profileOf)($this->b))
        ->and($this->course->teacherProfileForListing()?->getKey())->toBe(($this->profileOf)($this->b));

    ($this->as)($this->a);
    $this->putJson("/api/v1/courses/{$this->course->uuid}", ['title' => 'x'])->assertNotFound();
    ($this->as)($this->b);
    $this->getJson("/api/v1/courses/{$this->course->uuid}")->assertOk();
});

it('is refused to everybody but whoever runs the academy', function (): void {
    ($this->move)($this->b, $this->b)->assertNotFound();
    ($this->move)($this->a, $this->b)->assertForbidden();

    $helper = $this->addWorkspaceMember($this->workspace, Roles::ASSISTANT_TEACHER);
    AssistantAssignment::factory()->create(['workspace_id' => $this->workspace->getKey(), 'assistant_user_id' => $helper->getKey()])
        ->forceFill(['teacher_user_id' => $this->owner->getKey()])->save();
    expect(($this->move)($helper, $this->b)->status())->toBeIn([403, 404])
        ->and($this->course->refresh()->teacher_user_id)->toBe((int) $this->a->getKey());
});

it('refuses somebody who does not teach here, and the teacher it already has', function (): void {
    ($this->move)($this->owner, User::factory()->create())->assertUnprocessable()->assertJsonValidationErrors('teacher');
    ($this->move)($this->owner, $this->a)->assertUnprocessable()->assertJsonValidationErrors('teacher');
});

it('waits for a lesson that is ahead or in progress, and names it', function (string $status, int $startsIn): void {
    $session = ($this->session)([
        'status' => $status, 'starts_at' => now()->addMinutes($startsIn), 'ends_at' => now()->addMinutes($startsIn + 60),
    ]);

    ($this->move)($this->owner, $this->b)->assertUnprocessable()
        ->assertJsonPath('code', 'course_has_live_work')
        ->assertJsonPath('sessions.0.uuid', (string) $session->uuid)
        ->assertJsonPath('sessions_count', 1);
    expect($this->course->refresh()->teacher_user_id)->toBe((int) $this->a->getKey());

    $session->forceFill(['status' => 'cancelled'])->save();
    ($this->move)($this->owner, $this->b)->assertOk();
})->with([['scheduled', 600], ['live', -20]]);

it('waits for a private lesson request nobody answered', function (): void {
    $request = PrivateSessionRequest::query()->forceCreate([
        'uuid' => (string) Str::uuid(), 'workspace_id' => $this->workspace->getKey(), 'course_id' => $this->course->getKey(),
        'student_user_id' => User::factory()->create()->getKey(), 'teacher_profile_id' => ($this->profileOf)($this->a),
        'starts_at' => now()->addDays(2), 'duration_minutes' => 60, 'status' => 'pending', 'expires_at' => now()->addDay(),
    ]);
    ($this->move)($this->owner, $this->b)->assertUnprocessable()->assertJsonPath('pending_requests', 1);

    $request->forceFill(['status' => 'rejected'])->save();
    ($this->move)($this->owner, $this->b)->assertOk();
});

it('leaves a delivered lesson with the teacher who gave it', function (): void {
    $done = ($this->session)(['status' => 'completed', 'starts_at' => now()->subDays(2), 'ends_at' => now()->subDays(2)->addHour()]);
    ($this->move)($this->owner, $this->b)->assertOk();
    expect((int) $done->refresh()->teacher_profile_id)->toBe(($this->profileOf)($this->a));
});

it('lets one of two owners win when both hand it over at once', function (): void {
    // The loser read the course before the winner wrote.
    $stale = Course::query()->withoutWorkspaceScope()->findOrFail($this->course->getKey());
    ($this->move)($this->owner, $this->b)->assertOk();

    expect(fn () => app(TransferCourse::class)->handle($this->owner, $stale, (string) $this->owner->uuid))
        ->toThrow(fn (HttpException $refusal) => expect($refusal->getStatusCode())->toBe(409));
    expect($this->course->refresh()->teacher_user_id)->toBe((int) $this->b->getKey());
});

it('leaves the old teacher\'s limited assistant with nothing, never with everything', function (): void {
    $second = Course::factory()->create(['workspace_id' => $this->workspace->getKey(), 'created_by' => $this->a->getKey()]);
    $helper = $this->addWorkspaceMember($this->workspace, Roles::ASSISTANT_TEACHER);
    $assignment = AssistantAssignment::factory()->create(['workspace_id' => $this->workspace->getKey(), 'assistant_user_id' => $helper->getKey()]);
    $assignment->forceFill(['teacher_user_id' => $this->a->getKey()])->save();
    $assignment->scopes()->create(['course_id' => $this->course->getKey()]);

    ($this->move)($this->owner, $this->b)->assertOk();

    $row = collect($this->getJson('/api/v1/manage/assistants')->assertOk()->json('data'))->firstWhere('uuid', (string) $assignment->uuid);
    expect($row['courses'])->toBe([])->and($row['unavailable_courses_count'])->toBe(1)->and($row['is_confined'])->toBeTrue();

    ($this->as)($helper);
    foreach ([$this->course, $second] as $course) {
        $this->putJson("/api/v1/courses/{$course->uuid}", ['title' => 'x'])->assertNotFound();
    }
});

it('tells the new teacher about homework handed in, not the old one', function (): void {
    $student = User::factory()->create();
    $assignment = Assignment::factory()->create([
        'workspace_id' => $this->workspace->getKey(), 'course_id' => $this->course->getKey(), 'created_by' => $this->a->getKey(),
    ]);
    $submission = Submission::factory()->create([
        'workspace_id' => $this->workspace->getKey(), 'assignment_id' => $assignment->getKey(), 'student_user_id' => $student->getKey(),
    ]);
    $told = function () use ($submission): array {
        app()->forgetScopedInstances();
        DB::table('notifications')->delete();
        app(NotifyTeacherAssignmentSubmitted::class)->handle(new AssignmentSubmitted($submission->fresh()));

        return DB::table('notifications')->pluck('recipient_user_id')->map(fn ($id): int => (int) $id)->unique()->values()->all();
    };

    expect($told())->toBe([(int) $this->a->getKey()]);
    ($this->move)($this->owner, $this->b)->assertOk();
    expect($told())->toBe([(int) $this->b->getKey()]);
});
