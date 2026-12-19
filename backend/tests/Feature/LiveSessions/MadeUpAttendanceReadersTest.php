<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Identity\Models\ParentStudentRelation;
use App\Modules\Identity\Support\PlatformRole;
use App\Modules\LiveSessions\Actions\BookSeat;
use App\Modules\LiveSessions\Contracts\BroadcastProviderInterface;
use App\Modules\LiveSessions\Enums\AttendanceSource;
use App\Modules\LiveSessions\Enums\AttendanceStatus;
use App\Modules\LiveSessions\Enums\ClassSessionType;
use App\Modules\LiveSessions\Jobs\SyncTeacherCountersJob;
use App\Modules\LiveSessions\Models\Attendance;
use App\Modules\LiveSessions\Models\SessionBooking;
use App\Modules\Payments\Actions\ChargeSessionSeats;
use App\Modules\Payments\Models\CreditTransaction;
use App\Modules\Settlement\Actions\AccrueTeachingUnits;
use App\Modules\Settlement\Models\SettlementRate;
use App\Modules\Settlement\Models\TeachingUnit;
use App\Modules\Tenancy\Support\Roles;
use App\Shared\Contracts\SessionAttendanceDirectory;
use App\Shared\Support\GuardianPermission;
use App\Shared\Support\WorkspaceContext;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakeBroadcastProvider;

/*
| Spec 042 — who reads «not absent», and what a made-up session may move.
|
| The mark is written here by hand on purpose: this release teaches the readers
| and contains no writer. `present` from a recording or a file counts in the
| student's OWN record and moves nothing else.
|
| ⚠️ EVERY «unchanged» BELOW HAS A CONTROL that flips the same row to a manual
| `present` and sees the number move. Without it, a reader that answers zero for
| any reason at all would pass.
*/

beforeEach(function (): void {
    fakeSessionTimeline();
    $this->app->instance(BroadcastProviderInterface::class, new FakeBroadcastProvider);

    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($this->workspace, $this->owner);

    $this->course = courseWithRate((int) $this->workspace->getKey());
    $this->session = billableSession($this->workspace, $this->owner, $this->course, seatsTotal: 3);
    $this->session->forceFill(['type' => ClassSessionType::Group])->save();

    SettlementRate::factory()->group()->create([
        'teacher_profile_id' => $this->session->teacher_profile_id,
        'amount_minor' => 2500,
    ]);

    $this->student = $this->addWorkspaceMember($this->workspace, Roles::STUDENT);
    $this->createEnrollment($this->workspace, $this->course, $this->student);
    $this->setCurrentWorkspace($this->workspace, $this->owner);
    fundBooking($this->workspace, $this->student, $this->course, 3);

    app(BookSeat::class)->handle($this->session->refresh(), $this->student);

    // Notice given before the hour: the seat is exempt, so anything that
    // charges or pays for it afterwards can only have come from the mark.
    SessionBooking::query()->withoutWorkspaceScope()
        ->where('class_session_id', $this->session->getKey())
        ->update(['excused_at' => now(), 'excused_by_user_id' => $this->owner->getKey()]);

    $this->session->refresh()->forceFill(['billable_seats' => 1])->save();
    $this->session = deliverBillableSession($this->session->refresh(), $this->owner, []);

    $this->row = Attendance::query()->withoutWorkspaceScope()
        ->where('class_session_id', $this->session->getKey())
        ->where('student_user_id', $this->student->getKey())
        ->sole();
});

/** The row as the make-up will write it, or as a teacher's own hand would. */
function markPresentFrom(Attendance $row, AttendanceSource $source): void
{
    $row->forceFill([
        'status' => AttendanceStatus::Present,
        'source' => $source,
        'made_up_at' => $source->isMadeUp() ? now() : null,
    ])->save();
}

it('starts from a delivered session the student missed', function (): void {
    expect($this->row->status)->toBe(AttendanceStatus::Absent)
        ->and($this->session->refresh()->delivered_at)->not->toBeNull();
});

it('names how the session was made up, and leaves every other mark bare', function (): void {
    expect($this->row->statusLabel())->toBe('غائب');

    markPresentFrom($this->row, AttendanceSource::Recording);
    expect($this->row->statusLabel())->toBe('حاضر — شاهد التسجيل');

    markPresentFrom($this->row, AttendanceSource::File);
    expect($this->row->statusLabel())->toBe('حاضر — نزّل ملف الحصة');

    Sanctum::actingAs($this->owner);
    $this->getJson('/api/v1/class-sessions/'.$this->session->uuid.'/attendance')
        ->assertOk()
        ->assertJsonPath('data.0.status_label', 'حاضر — نزّل ملف الحصة')
        ->assertJsonPath('data.0.made_up_at', $this->row->refresh()->made_up_at?->toIso8601String());

    markPresentFrom($this->row, AttendanceSource::Manual);
    expect($this->row->statusLabel())->toBe('حاضر');
});

it('earns no points, no rating weight and no content', function (AttendanceSource $source): void {
    // A seat that is no longer held, so content could open by the mark alone.
    SessionBooking::query()->withoutWorkspaceScope()
        ->where('class_session_id', $this->session->getKey())
        ->update(['status' => 'cancelled']);

    $directory = app(SessionAttendanceDirectory::class);
    $sessionId = (int) $this->session->getKey();
    $workspaceId = (int) $this->workspace->getKey();

    markPresentFrom($this->row, $source);

    expect($directory->attendedSessionCountInWorkspace($this->student, $workspaceId))->toBe(0)
        ->and($directory->paidSessionIdsFor($this->student, [$sessionId]))->toBe([])
        // …and it DOES satisfy «attended the previous session».
        ->and($directory->attendedSessionIds($this->student, [$sessionId]))->toBe([$sessionId]);

    markPresentFrom($this->row, AttendanceSource::Manual);

    expect($directory->attendedSessionCountInWorkspace($this->student, $workspaceId))->toBe(1)
        ->and($directory->paidSessionIdsFor($this->student, [$sessionId]))->toBe([$sessionId]);
})->with([AttendanceSource::Recording, AttendanceSource::File]);

it('is nobody in the list points are paid from, and nobody the teacher taught', function (AttendanceSource $source): void {
    $directory = app(SessionAttendanceDirectory::class);
    $taught = function (): int {
        (new SyncTeacherCountersJob((int) $this->session->teacher_profile_id))->handle(app(WorkspaceContext::class));

        return (int) $this->session->teacherProfile()->sole()->students_taught_count;
    };

    markPresentFrom($this->row, $source);

    expect([...$directory->attendeeUserIds((int) $this->session->getKey())])->toBe([])
        ->and($taught())->toBe(0);

    markPresentFrom($this->row, AttendanceSource::Manual);

    expect([...$directory->attendeeUserIds((int) $this->session->getKey())])->toHaveCount(1)
        ->and($taught())->toBe(1);
})->with([AttendanceSource::Recording, AttendanceSource::File]);

it('counts as attended for the guardian, and says how many were made up', function (): void {
    $this->session->forceFill(['starts_at' => now()->subHour()])->save();
    markPresentFrom($this->row, AttendanceSource::Recording);

    $guardian = User::factory()->create(['platform_role' => PlatformRole::Parent]);
    ParentStudentRelation::factory()
        ->withPermissions([GuardianPermission::Attendance])
        ->create([
            'guardian_user_id' => $guardian->getKey(),
            'student_user_id' => $this->student->getKey(),
            'student_name' => $this->student->first_name,
        ]);

    Sanctum::actingAs($guardian);

    $this->getJson('/api/v1/attendance/children/summary?student='.$this->student->uuid)
        ->assertOk()
        ->assertJsonPath('data.present', 1)
        ->assertJsonPath('data.made_up', 1)
        ->assertJsonPath('data.total', 1)
        ->assertJsonPath('data.rate_pct', 100);
});

it('charges nobody and pays nobody, even when both listeners run again', function (): void {
    $money = fn (): array => [
        (int) CreditTransaction::query()->withoutWorkspaceScope()->count(),
        (int) billingBalance($this->workspace, $this->student, $this->course)->remaining_credits,
        (int) TeachingUnit::query()->withoutWorkspaceScope()->sum('amount_minor'),
    ];
    $settle = function (array $subscribers): void {
        $session = $this->session->refresh();
        app(ChargeSessionSeats::class)->handle($session, (int) $session->billable_seats);
        app(AccrueTeachingUnits::class)->handle(
            $session,
            (int) $session->billable_seats,
            $subscribers,
            $session->charged_seats,
        );
    };

    $settle([]);
    $before = $money();

    markPresentFrom($this->row, AttendanceSource::Recording);

    /*
    | ⚠️ SETTLED FROM NOTHING AND AS A SUBSCRIBER. A subscriber's seat is the one
    | the teacher earns by ATTENDANCE, so it is the only seat this mark could
    | reach — and a unit left over from the first run would answer for the second.
    */
    TeachingUnit::query()->withoutWorkspaceScope()->delete();
    $settle([(int) $this->student->getKey()]);

    expect($money())->toBe($before)
        ->and($this->row->refresh()->credit_verdict_at)->toBeNull()
        ->and($this->row->first_joined_at)->toBeNull();

    // The control: somebody who WAS in the room does earn the teacher the rate.
    $this->row->forceFill(['first_joined_at' => now()])->save();
    TeachingUnit::query()->withoutWorkspaceScope()->delete();
    $settle([(int) $this->student->getKey()]);

    expect($money()[2])->toBe(2500);
});
