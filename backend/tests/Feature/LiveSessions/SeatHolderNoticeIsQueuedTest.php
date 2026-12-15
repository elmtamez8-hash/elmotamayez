<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Courses\Models\Course;
use App\Modules\Identity\Models\ParentStudentRelation;
use App\Modules\LiveSessions\Actions\BookSeat;
use App\Modules\LiveSessions\Actions\CancelClassSession;
use App\Modules\LiveSessions\Listeners\NotifySeatHolders;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\Marketplace\Models\TeacherProfile;
use App\Modules\Notifications\Support\NotificationType;
use App\Modules\Tenancy\Support\Roles;
use App\Shared\Support\WorkspaceContext;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/*
| «لن تُعقد الحصة» is sent from the queue, never inside the teacher's request.
|
| `NotifySeatHolders` used to run synchronously, so cancelling — and above all a
| workspace freeze, which suspends every session in its window — wrote one
| notification per seat holder and per guardian, with their deliveries, before
| the teacher's request could return.
|
| The audience still travels ON the event (`seatHolderIds`): by the time the job
| runs the seats are released, so a listener that re-read the bookings would
| find nobody — or everybody who ever cancelled.
|
| ⚠️ Only `CallQueuedListener` is faked, and only after the fixture is built: a
| bare `Queue::fake()` would swallow the fixture's own jobs too.
*/

function seatHolderNoticesSent(): int
{
    return DB::table('notifications')
        ->where('type', NotificationType::SessionCancelled->value)
        ->count();
}

beforeEach(function (): void {
    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($this->workspace, $this->owner);

    $this->teacher = TeacherProfile::factory()->create(['user_id' => $this->owner->getKey()]);
    $this->course = Course::factory()->published()->create(['created_by' => $this->owner->getKey()]);
    $this->session = ClassSession::factory()->create(['teacher_profile_id' => $this->teacher->getKey()]);

    $this->students = [];

    foreach ([1, 2] as $ignored) {
        $student = $this->addWorkspaceMember($this->workspace, Roles::STUDENT);
        $this->createEnrollment($this->workspace, $this->course, $student);
        $this->setCurrentWorkspace($this->workspace, $this->owner);
        app(BookSeat::class)->handle($this->session->refresh(), $student);
        $this->setCurrentWorkspace($this->workspace, $this->owner);
        $this->students[] = $student;
    }

    $this->guardian = User::factory()->create();
    ParentStudentRelation::factory()->parent()->create([
        'student_user_id' => $this->students[0]->getKey(),
        'guardian_user_id' => $this->guardian->getKey(),
    ]);
});

it('returns from the cancellation without sending anything, and queues the notice', function (): void {
    Queue::fake([CallQueuedListener::class]);

    app(CancelClassSession::class)->handle($this->session->refresh(), 'ظرف طارئ');

    expect(seatHolderNoticesSent())->toBe(0);

    Queue::assertPushed(
        CallQueuedListener::class,
        static fn (CallQueuedListener $job): bool => $job->class === NotifySeatHolders::class,
    );
});

it('tells every seat holder and their guardian once the queued job runs', function (): void {
    Queue::fake([CallQueuedListener::class]);

    app(CancelClassSession::class)->handle($this->session->refresh(), 'ظرف طارئ');

    // A worker carries no request's workspace. Run it from a DIFFERENT one, so
    // anything that leaned on the teacher's context would read the wrong rows.
    [$elsewhere] = $this->createWorkspaceWithOwner();

    $ran = app(WorkspaceContext::class)->forWorkspace(
        (int) $elsewhere->getKey(),
        fn (): int => runFakedQueuedListener(NotifySeatHolders::class),
    );

    $recipients = DB::table('notifications')
        ->where('type', NotificationType::SessionCancelled->value)
        ->pluck('recipient_user_id')
        ->map(static fn (mixed $id): int => (int) $id)
        ->sort()
        ->values()
        ->all();

    $expected = collect([...$this->students, $this->guardian])
        ->map(static fn ($user): int => (int) $user->getKey())
        ->sort()
        ->values()
        ->all();

    expect($ran)->toBe(1)
        ->and($recipients)->toBe($expected)
        ->and(DB::table('notifications')
            ->where('type', NotificationType::SessionCancelled->value)
            ->distinct()
            ->pluck('workspace_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all())->toBe([(int) $this->workspace->getKey()]);
});
