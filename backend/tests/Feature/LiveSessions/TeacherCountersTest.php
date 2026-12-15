<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\LiveSessions\Enums\ClassSessionStatus;
use App\Modules\LiveSessions\Enums\SessionCanceller;
use App\Modules\LiveSessions\Jobs\SyncTeacherCountersJob;
use App\Modules\LiveSessions\Models\Attendance;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\LiveSessions\Models\SessionBooking;
use App\Modules\Marketplace\Models\TeacherProfile;
use App\Shared\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

/*
| SC-012 and SC-019 — the four counters teacher_profiles has carried since spec
| 001 with nothing writing to them.
|
| The second assertion here is the one that matters most and reads as a
| contradiction until you know the rule: `attendance_rate` measures the
| TEACHER's attendance, not their students' (FR-062 · FR-063). A class where
| everybody stayed home must not move it by a point, or one unreliable student
| could drag down a profile the marketplace ranks on.
*/

beforeEach(function (): void {
    Queue::fake();

    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($this->workspace, $this->owner);

    $this->teacher = TeacherProfile::factory()->create(['user_id' => $this->owner->getKey()]);
});

/** @param 'delivered'|'missed'|'cancelled' $outcome */
function sessionWithOutcome(string $outcome, int $daysAgo): ClassSession
{
    $startsAt = CarbonImmutable::now()->subDays($daysAgo);

    return ClassSession::factory()->create([
        'teacher_profile_id' => test()->teacher->getKey(),
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addHour(),
        'duration_minutes' => 60,
        'status' => $outcome === 'cancelled' ? ClassSessionStatus::Cancelled : ClassSessionStatus::Completed,
        'delivered_at' => $outcome === 'delivered' ? $startsAt->addHour() : null,
    ]);
}

it('counts delivered sessions and the teacher own attendance rate', function (): void {
    sessionWithOutcome('delivered', 10);
    sessionWithOutcome('delivered', 9);
    sessionWithOutcome('delivered', 8);
    sessionWithOutcome('missed', 7);

    (new SyncTeacherCountersJob((int) $this->teacher->getKey()))->handle(app(WorkspaceContext::class));

    $profile = $this->teacher->refresh();

    expect($profile->completed_sessions_count)->toBe(3)
        // Three of four sessions taught.
        ->and($profile->attendance_rate)->toBe(75)
        ->and($profile->first_session_at)->not->toBeNull();
});

// FR-026 — a holiday is not a failure to teach, and must not enter either side
// of the ratio.
it('keeps cancelled sessions out of the rate', function (): void {
    sessionWithOutcome('delivered', 5);
    sessionWithOutcome('cancelled', 4);

    (new SyncTeacherCountersJob((int) $this->teacher->getKey()))->handle(app(WorkspaceContext::class));

    $profile = $this->teacher->refresh();

    expect($profile->attendance_rate)->toBe(100)
        ->and($profile->cancelled_sessions_count)->toBe(1)
        ->and($profile->completed_sessions_count)->toBe(1);
});

// A teacher who has taught nothing has not failed to turn up. Null, not zero —
// and the marketplace filters on that distinction rather than comparing against
// a number that does not exist.
it('leaves the rate null with no countable sessions', function (): void {
    sessionWithOutcome('cancelled', 3);

    (new SyncTeacherCountersJob((int) $this->teacher->getKey()))->handle(app(WorkspaceContext::class));

    expect($this->teacher->refresh()->attendance_rate)->toBeNull();
});

/*
| SC-019 — the headline: student absence does not touch the teacher's figures.
|
| Same two sessions, both delivered. In the second run every student is marked
| absent. The teacher's numbers must be byte-identical.
*/
it('does not move a single point when every student is absent', function (): void {
    $first = sessionWithOutcome('delivered', 6);
    $second = sessionWithOutcome('delivered', 5);

    (new SyncTeacherCountersJob((int) $this->teacher->getKey()))->handle(app(WorkspaceContext::class));

    $before = $this->teacher->refresh()->only([
        'completed_sessions_count',
        'cancelled_sessions_count',
        'attendance_rate',
    ]);

    foreach ([$first, $second] as $session) {
        Attendance::factory()->count(5)->create([
            'class_session_id' => $session->getKey(),
            'workspace_id' => $this->workspace->getKey(),
        ]);
    }

    (new SyncTeacherCountersJob((int) $this->teacher->getKey()))->handle(app(WorkspaceContext::class));

    expect($this->teacher->refresh()->only([
        'completed_sessions_count',
        'cancelled_sessions_count',
        'attendance_rate',
    ]))->toEqual($before);
});

// SC-012 — the aggregate matches the record after a long run, which is what
// makes storing it instead of deriving it safe (FR-027).
it('matches the session record after a hundred sessions', function (): void {
    foreach (range(1, 100) as $index) {
        sessionWithOutcome($index % 4 === 0 ? 'missed' : 'delivered', 200 - $index);
    }

    (new SyncTeacherCountersJob((int) $this->teacher->getKey()))->handle(app(WorkspaceContext::class));

    $profile = $this->teacher->refresh();

    expect($profile->completed_sessions_count)->toBe(75)
        ->and($profile->attendance_rate)->toBe(75);
});

/*
| ⚠️ `students_taught_count` HAD THREE READERS AND NO WRITER, AND PRODUCTION SAID
| SO: eleven delivered sessions beside zero students taught (2026-08-31).
|
| The home page's «طالب», every teacher's public «طلاب درّسهم» and the panel's own
| column all read it, and nothing outside the factory and the demo seeders had
| ever written it — so it was zero for every real teacher, permanently, with
| nothing failing anywhere. It was missing from THIS job's `forceFill`, one line
| below its siblings.
|
| The three assertions below guard the three ways the obvious implementation gets
| it wrong, and each of them would still leave a green «it counts something».
*/
it('counts distinct students who attended a delivered session', function (): void {
    $delivered = sessionWithOutcome('delivered', 5);
    $another = sessionWithOutcome('delivered', 4);
    $missed = sessionWithOutcome('missed', 3);

    $sara = User::factory()->create();
    $omar = User::factory()->create();
    $absentee = User::factory()->create();

    $attend = function (ClassSession $session, User $user, string $status): void {
        // A seat behind every row, as production has: a row with no booking is
        // staff in the room and never counted (2026-09-26 —
        // `StaffPresenceIsNotAttendanceTest`).
        SessionBooking::factory()->create([
            'class_session_id' => $session->getKey(),
            'workspace_id' => $this->workspace->getKey(),
            'student_user_id' => $user->getKey(),
        ]);

        Attendance::factory()->create([
            'class_session_id' => $session->getKey(),
            'workspace_id' => $this->workspace->getKey(),
            'student_user_id' => $user->getKey(),
            'status' => $status,
        ]);
    };

    // ⚠️ ONE PERSON IN TWO SESSIONS IS ONE STUDENT. Counting attendance ROWS
    // instead of distinct people inflates the public figure by however many
    // lessons each student took — which is the number that grows fastest.
    $attend($delivered, $sara, 'present');
    $attend($another, $sara, 'late');
    $attend($delivered, $omar, 'present');

    // Marked absent: they did not attend, so they are not somebody taught.
    $attend($delivered, $absentee, 'absent');

    // ⚠️ ON A SESSION THAT WAS NEVER DELIVERED. Counting it would credit a
    // teacher for a lesson they did not give.
    $attend($missed, User::factory()->create(), 'present');

    /*
    | ⚠️ AND THE HOST HAS AN ATTENDANCE ROW ON PURPOSE — `CloseClassSession`
    | judges delivery, and so the teacher's pay, from it. Left in the count,
    | every teacher is one of their own students and the public number is off by
    | one for everybody.
    */
    $attend($delivered, $this->owner, 'present');

    (new SyncTeacherCountersJob((int) $this->teacher->getKey()))->handle(app(WorkspaceContext::class));

    expect($this->teacher->refresh()->students_taught_count)->toBe(2);
});

it('reports no students taught before the first delivered session', function (): void {
    /*
    | Zero here is the truth, not a failure — and it is what the live site showed
    | for a different reason entirely. The case exists so a later reader can tell
    | «nobody yet» from «the column is dead again».
    */
    sessionWithOutcome('missed', 2);

    (new SyncTeacherCountersJob((int) $this->teacher->getKey()))->handle(app(WorkspaceContext::class));

    expect($this->teacher->refresh()->students_taught_count)->toBe(0);
});

/*
| The job runs after EVERY session a teacher closes, and it used to hydrate the
| teacher's whole career to count it in PHP — then send every delivered session
| id back as a literal `IN (…)` list. Both grow for ever. The counts are asked of
| the database now, and the rules still live in the enums; this case pins every
| one of those rules beside the cost.
*/
it('counts the whole history without loading it, and keeps every rule', function (): void {
    $earliestDelivered = sessionWithOutcome('delivered', 40);
    // An earlier session that was not delivered never sets the first-session date.
    sessionWithOutcome('missed', 50);

    foreach (range(1, 30) as $daysAgo) {
        sessionWithOutcome('delivered', $daysAgo);
    }

    // Interrupted counts on both sides of the rate, like a completed one.
    $startsAt = CarbonImmutable::now()->subDays(35);
    ClassSession::factory()->create([
        'teacher_profile_id' => $this->teacher->getKey(),
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addHour(),
        'duration_minutes' => 60,
        'status' => ClassSessionStatus::Interrupted,
        'delivered_at' => null,
    ]);

    // Cancellations: the teacher's (and a null — the history before the column)
    // count against them; a student's in-time give-back and the system's do not.
    foreach ([SessionCanceller::Teacher, null, SessionCanceller::Student, SessionCanceller::System] as $index => $canceller) {
        sessionWithOutcome('cancelled', 60 + $index)->forceFill(['cancelled_by' => $canceller])->save();
    }

    $student = User::factory()->create();
    SessionBooking::factory()->create([
        'class_session_id' => $earliestDelivered->getKey(),
        'workspace_id' => $this->workspace->getKey(),
        'student_user_id' => $student->getKey(),
    ]);
    Attendance::factory()->create([
        'class_session_id' => $earliestDelivered->getKey(),
        'workspace_id' => $this->workspace->getKey(),
        'student_user_id' => $student->getKey(),
        'status' => 'present',
    ]);

    $hydrated = 0;
    Event::listen('eloquent.retrieved: '.ClassSession::class, function () use (&$hydrated): void {
        $hydrated++;
    });

    $widestBindings = 0;
    DB::listen(function (QueryExecuted $query) use (&$widestBindings): void {
        $widestBindings = max($widestBindings, count($query->bindings));
    });

    (new SyncTeacherCountersJob((int) $this->teacher->getKey()))->handle(app(WorkspaceContext::class));

    $profile = $this->teacher->refresh();

    expect($hydrated)->toBe(0)
        // No query carries the teacher's career as bindings.
        ->and($widestBindings)->toBeLessThan(15)
        ->and($profile->completed_sessions_count)->toBe(31)
        // 31 delivered of 33 countable (31 + missed + interrupted).
        ->and($profile->attendance_rate)->toBe((int) round(31 / 33 * 100))
        ->and($profile->cancelled_sessions_count)->toBe(2)
        ->and($profile->students_taught_count)->toBe(1)
        ->and($profile->first_session_at?->toDateTimeString())->toBe($earliestDelivered->starts_at->toDateTimeString());
});
