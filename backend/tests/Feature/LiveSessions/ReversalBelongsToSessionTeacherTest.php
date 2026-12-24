<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\LiveSessions\Actions\BookSeat;
use App\Modules\LiveSessions\Contracts\BroadcastProviderInterface;
use App\Modules\LiveSessions\Enums\AttendanceStatus;
use App\Modules\LiveSessions\Jobs\CloseClassSessionJob;
use App\Modules\LiveSessions\Jobs\SendSessionReportsJob;
use App\Modules\LiveSessions\Models\Attendance;
use App\Modules\Settlement\Enums\TeachingUnitStatus;
use App\Modules\Settlement\Models\TeachingUnit;
use App\Modules\Tenancy\Support\Roles;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakeBroadcastProvider;

/*
| An excuse accepted after the seat was charged gives the student the credit
| back and takes the hour out of the SESSION TEACHER's pay. The workspace owner
| holds the permission that unlocks it, so before this an owner could reduce a
| co-teacher's paid hours — any month, no two-factor. The fixture is a session
| taught by a co-teacher, the owner being someone else, and an hour that was
| really charged (otherwise there is nothing to take and every assertion is hollow).
*/

beforeEach(function (): void {
    Queue::fake([CloseClassSessionJob::class, SendSessionReportsJob::class]);
    $this->app->instance(BroadcastProviderInterface::class, new FakeBroadcastProvider);

    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->teacher = $this->addWorkspaceMember($this->workspace, Roles::TEACHER);
    $this->setCurrentWorkspace($this->workspace, $this->owner);

    $this->course = courseWithRate((int) $this->workspace->getKey());
    // The course is the co-teacher's own, or the room's door refuses them.
    $this->course->forceFill(['teacher_user_id' => $this->teacher->getKey()])->save();
    $this->session = billableSession($this->workspace, $this->teacher, $this->course, seatsTotal: 5);

    $this->student = $this->addWorkspaceMember($this->workspace, Roles::STUDENT);
    $this->createEnrollment($this->workspace, $this->course, $this->student);
    $this->setCurrentWorkspace($this->workspace, $this->owner);
    fundBooking($this->workspace, $this->student, $this->course, 3);
    app(BookSeat::class)->handle($this->session->refresh(), $this->student);

    $this->session->refresh()->forceFill(['billable_seats' => 1])->save();
    $this->session = deliverBillableSession($this->session->refresh(), $this->teacher, [$this->student]);

    $this->row = Attendance::query()->withoutWorkspaceScope()
        ->where('class_session_id', $this->session->getKey())
        ->where('student_user_id', $this->student->getKey())
        ->sole();
});

function reversedUnitsOf(object $test): int
{
    return TeachingUnit::query()->withoutWorkspaceScope()
        ->where('class_session_id', $test->session->getKey())
        ->where('status', TeachingUnitStatus::Reversed)
        ->count();
}

function excuseAs(object $test, User $actor): TestResponse
{
    Sanctum::actingAs($actor);

    return $test->postJson("/api/v1/attendances/{$test->row->uuid}/override", [
        'status' => AttendanceStatus::Excused->value,
        'reason' => 'عذر بعد الحصة',
    ]);
}

it('refuses the owner taking a charged hour out of a co-teacher\'s pay', function (): void {
    expect($this->row->credit_verdict_at)->not->toBeNull();

    excuseAs($this, $this->owner)
        ->assertForbidden()
        ->assertJsonPath('code', 'reversal_not_yours');

    expect((int) billingBalance($this->workspace, $this->student, $this->course)->remaining_credits)->toBe(2)
        ->and(reversedUnitsOf($this))->toBe(0)
        ->and($this->row->refresh()->status)->not->toBe(AttendanceStatus::Excused);
});

// The owner giving back an hour they taught themselves stays allowed: that is
// OverrideAttendanceDirectionTest, whose session is taught by the owner.
