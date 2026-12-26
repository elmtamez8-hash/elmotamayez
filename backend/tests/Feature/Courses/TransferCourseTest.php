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
use App\Modules\Notifications\Models\Notification;
use App\Modules\Notifications\Support\NotificationType;
use App\Modules\Tenancy\Support\Roles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
| Spec 043 · US5 — the owner hands a course to another teacher, the lessons
| ahead and the unanswered requests with it.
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

it('takes the lessons ahead along: the new teacher hosts them, the old one no longer can', function (): void {
    $ahead = ($this->session)(['status' => 'scheduled', 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour()]);
    $frozen = ($this->session)(['status' => 'suspended', 'starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(3)->addHour()]);
    // Taught by the owner on this course: not the old teacher's to give.
    $ownerProfile = TeacherProfile::factory()->create(['workspace_id' => $this->workspace->getKey(), 'user_id' => $this->owner->getKey()]);
    $owners = ($this->session)(['teacher_profile_id' => $ownerProfile->getKey(), 'status' => 'scheduled', 'starts_at' => now()->addDays(5), 'ends_at' => now()->addDays(5)->addHour()]);

    ($this->move)($this->owner, $this->b)->assertOk();

    expect((int) $ahead->refresh()->teacher_profile_id)->toBe(($this->profileOf)($this->b))
        ->and((int) $ahead->transferred_from_profile_id)->toBe(($this->profileOf)($this->a))
        ->and($owners->refresh()->transferred_from_profile_id)->toBeNull()
        ->and((int) $frozen->refresh()->teacher_profile_id)->toBe(($this->profileOf)($this->b))
        ->and((int) $owners->refresh()->teacher_profile_id)->toBe((int) $ownerProfile->getKey());
    ($this->as)($this->b);
    expect($this->b->can('host', $ahead->fresh()))->toBeTrue();
    ($this->as)($this->a);
    expect($this->a->can('host', $ahead->fresh()))->toBeFalse();
});

it('remembers the first teacher across two transfers', function (): void {
    $ahead = ($this->session)(['status' => 'scheduled', 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour()]);
    [$c] = $this->addTeacher($this->workspace);
    TeacherProfile::factory()->create(['workspace_id' => $this->workspace->getKey(), 'user_id' => $c->getKey()]);

    ($this->move)($this->owner, $this->b)->assertOk();
    ($this->move)($this->owner, $c)->assertOk();

    expect((int) $ahead->refresh()->teacher_profile_id)->toBe(($this->profileOf)($c))
        ->and((int) $ahead->transferred_from_profile_id)->toBe(($this->profileOf)($this->a));
});

it('waits for a lesson in progress, and names it', function (string $status, int $startsIn): void {
    $session = ($this->session)([
        'status' => $status, 'starts_at' => now()->addMinutes($startsIn), 'ends_at' => now()->addMinutes($startsIn + 60),
    ]);

    ($this->move)($this->owner, $this->b)->assertUnprocessable()
        ->assertJsonPath('code', 'course_has_live_work')
        ->assertJsonPath('sessions.0.uuid', (string) $session->uuid)
        ->assertJsonPath('sessions_count', 1);
    expect($this->course->refresh()->teacher_user_id)->toBe((int) $this->a->getKey());

    $session->forceFill(['status' => 'completed'])->save();
    ($this->move)($this->owner, $this->b)->assertOk();
})->with(['running' => ['live', -20], 'opened early' => ['live', 5], 'started, room not opened' => ['scheduled', -5]]);

it('stops at an hour the new teacher is already teaching, and moves nothing', function (): void {
    $day = now()->addDays(2)->startOfHour();
    $free = ($this->session)(['status' => 'scheduled', 'starts_at' => $day->copy()->subDay(), 'ends_at' => $day->copy()->subDay()->addHour()]);
    $clash = ($this->session)(['status' => 'scheduled', 'starts_at' => $day, 'ends_at' => $day->copy()->addHour()]);
    $busy = ($this->session)([
        'course_id' => null, 'teacher_profile_id' => ($this->profileOf)($this->b), 'status' => 'scheduled',
        'starts_at' => $day->copy()->addMinutes(30), 'ends_at' => $day->copy()->addMinutes(90),
    ]);

    ($this->move)($this->owner, $this->b)->assertUnprocessable()
        ->assertJsonPath('sessions.0.uuid', (string) $clash->uuid)->assertJsonPath('sessions_count', 1);
    expect($this->course->refresh()->teacher_user_id)->toBe((int) $this->a->getKey())
        ->and((int) $free->refresh()->teacher_profile_id)->toBe(($this->profileOf)($this->a));

    // Back to back is not a clash.
    $busy->forceFill(['starts_at' => $day->copy()->addHour(), 'ends_at' => $day->copy()->addHours(2)])->save();
    ($this->move)($this->owner, $this->b)->assertOk();
});

it('refuses to put lessons on the owner\'s calendar when the new teacher has no profile yet', function (): void {
    $ahead = ($this->session)(['status' => 'scheduled', 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour()]);
    DB::table('teacher_profiles')->where('user_id', $this->b->getKey())->delete();

    ($this->move)($this->owner, $this->b)->assertUnprocessable()->assertJsonValidationErrors('teacher');

    $ahead->delete();
    ($this->move)($this->owner, $this->b)->assertOk();
});

it('hands an unanswered private request to the new teacher, and leaves an answered one', function (): void {
    $ask = fn (string $status, int $day): PrivateSessionRequest => PrivateSessionRequest::query()->forceCreate([
        'uuid' => (string) Str::uuid(), 'workspace_id' => $this->workspace->getKey(), 'course_id' => $this->course->getKey(),
        'student_user_id' => User::factory()->create()->getKey(), 'teacher_profile_id' => ($this->profileOf)($this->a),
        'starts_at' => now()->addDays($day), 'duration_minutes' => 60, 'status' => $status, 'expires_at' => now()->addDay(),
    ]);
    [$waiting, $answered] = [$ask('pending', 2), $ask('rejected', 3)];

    ($this->move)($this->owner, $this->b)->assertOk();

    expect((int) $waiting->refresh()->teacher_profile_id)->toBe(($this->profileOf)($this->b))
        ->and((int) $answered->refresh()->teacher_profile_id)->toBe(($this->profileOf)($this->a));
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

it('tells the students who can still open the course, by the new teacher\'s name, and nobody when it is refused', function (): void {
    [$active, $finished, $ended] = [User::factory()->create(), User::factory()->create(), User::factory()->create()];
    $this->createEnrollment($this->workspace, $this->course, $active);
    $this->createEnrollment($this->workspace, $this->course, $finished)->forceFill(['status' => 'completed'])->save();
    $this->createEnrollment($this->workspace, $this->course, $ended)->forceFill(['status' => 'expired'])->save();
    $told = fn () => Notification::query()->withoutGlobalScopes()->where('type', NotificationType::CourseTeacherChanged->value)->get();

    $running = ($this->session)(['status' => 'live', 'starts_at' => now()->subMinutes(5), 'ends_at' => now()->addHour()]);
    ($this->move)($this->owner, $this->b)->assertUnprocessable();
    expect($told())->toBeEmpty();

    $running->forceFill(['status' => 'completed'])->save();
    ($this->move)($this->owner, $this->b)->assertOk();

    expect($told()->pluck('recipient_user_id')->map(fn ($id): int => (int) $id)->sort()->values()->all())
        ->toBe([(int) $active->getKey(), (int) $finished->getKey()])
        ->and($told()->first()->body)->toContain($this->b->name)->toContain($this->course->title)
        ->and($told()->first()->action_url)->toBe('/enrollments/'.$this->course->uuid);
});

it('tells the new teacher what came with the course, and not an owner who took it themselves', function (): void {
    foreach ([1, 3] as $day) {
        ($this->session)(['status' => 'scheduled', 'starts_at' => now()->addDays($day), 'ends_at' => now()->addDays($day)->addHour()]);
    }
    PrivateSessionRequest::query()->forceCreate([
        'uuid' => (string) Str::uuid(), 'workspace_id' => $this->workspace->getKey(), 'course_id' => $this->course->getKey(),
        'student_user_id' => User::factory()->create()->getKey(), 'teacher_profile_id' => ($this->profileOf)($this->a),
        'starts_at' => now()->addDays(5), 'duration_minutes' => 60, 'status' => 'pending', 'expires_at' => now()->addDay(),
    ]);
    $told = fn () => Notification::query()->withoutGlobalScopes()->where('type', NotificationType::CourseReceived->value)->get();

    ($this->move)($this->owner, $this->b)->assertOk();

    $notice = $told()->sole();
    expect((int) $notice->recipient_user_id)->toBe((int) $this->b->getKey())
        ->and($notice->body)->toContain($this->course->title)->toContain('انتقلت معه: 2.')->toContain('ردّك: 1.')
        ->and($notice->action_url)->toBe('/manage/courses/'.$this->course->uuid.'/content');

    TeacherProfile::factory()->create(['workspace_id' => $this->workspace->getKey(), 'user_id' => $this->owner->getKey()]);
    ($this->move)($this->owner, $this->owner)->assertOk();
    expect($told())->toHaveCount(1);
});
