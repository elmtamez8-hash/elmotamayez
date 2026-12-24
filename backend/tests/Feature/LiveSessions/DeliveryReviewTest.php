<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Courses\Models\Course;
use App\Modules\LiveSessions\Actions\BookSeat;
use App\Modules\LiveSessions\Actions\CloseClassSession;
use App\Modules\LiveSessions\Actions\DecideDeliveryReview;
use App\Modules\LiveSessions\Contracts\BroadcastProviderInterface;
use App\Modules\LiveSessions\Enums\ClassSessionStatus;
use App\Modules\LiveSessions\Events\SessionCompleted;
use App\Modules\LiveSessions\Events\SessionDelivered;
use App\Modules\LiveSessions\Filament\Pages\ReviewUnprovenSessions;
use App\Modules\LiveSessions\Jobs\CloseClassSessionJob;
use App\Modules\LiveSessions\Jobs\MarkAbsenteesJob;
use App\Modules\LiveSessions\Models\Attendance;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\Marketplace\Models\TeacherProfile;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Notifications\Support\NotificationType;
use App\Modules\Payments\Jobs\SweepStaleCreditHoldsJob;
use App\Modules\Tenancy\Support\Permissions;
use App\Modules\Tenancy\Support\Roles;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\Support\FakeBroadcastProvider;

/*
| A lesson is charged and paid only when the broadcast service saw its host in
| the room, or when the platform says so (owner decision 2026-12-23).
*/

beforeEach(function (): void {
    Queue::fake([CloseClassSessionJob::class, MarkAbsenteesJob::class]);

    $this->broadcast = new FakeBroadcastProvider;
    $this->app->instance(BroadcastProviderInterface::class, $this->broadcast);

    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($this->workspace, $this->owner);

    $teacher = TeacherProfile::factory()->create([
        'workspace_id' => $this->workspace->getKey(),
        'user_id' => $this->owner->getKey(),
    ]);
    $this->course = Course::factory()->published()->create([
        'workspace_id' => $this->workspace->getKey(),
        'created_by' => $this->owner->getKey(),
    ]);
    $this->session = ClassSession::factory()->create([
        'workspace_id' => $this->workspace->getKey(),
        'teacher_profile_id' => $teacher->getKey(),
        'course_id' => $this->course->getKey(),
        'starts_at' => CarbonImmutable::now()->addMinutes(5),
        'ends_at' => CarbonImmutable::now()->addMinutes(15),
        'duration_minutes' => 10,
    ]);
    $this->student = $this->addWorkspaceMember($this->workspace, Roles::STUDENT);
    $this->createEnrollment($this->workspace, $this->course, $this->student);
    fundBooking($this->workspace, $this->student, $this->course);
    $this->setCurrentWorkspace($this->workspace, $this->owner);
    app(BookSeat::class)->handle($this->session, $this->student);
    ClassSession::query()->whereKey($this->session->getKey())->update(['billable_seats' => 1]);

    $this->officer = User::factory()->withTwoFactor()->create(['is_super_admin' => true]);
    $this->remaining = fn (): int => (int) DB::table('credit_balances')
        ->where('student_user_id', $this->student->getKey())->value('remaining_credits');
});

/** The teacher beats through the whole lesson, then it closes. */
function teachByBeats(): ClassSession
{
    $test = test();
    $url = "/api/v1/class-sessions/{$test->session->uuid}";

    Sanctum::actingAs($test->owner);
    $test->postJson("{$url}/join")->assertOk();
    $test->travel(5)->minutes();

    foreach (range(1, 22) as $ignored) {
        $test->postJson("{$url}/presence")->assertOk();
        $test->travel(30)->seconds();
    }

    return app(CloseClassSession::class)->handle($test->session->fresh());
}

it('closes a lesson the service saw the teacher in, and asks only once', function (): void {
    $before = ($this->remaining)();
    $closed = teachByBeats();

    expect($closed->status)->toBe(ClassSessionStatus::Completed)
        ->and($closed->delivered_at)->not->toBeNull()
        ->and($closed->delivery_review_requested_at)->toBeNull()
        ->and($this->broadcast->inRoomAsked)->toBe(1)
        ->and(($this->remaining)())->toBe($before - 1);
});

it('holds a lesson the service never saw the teacher in', function (?bool $answer): void {
    $this->broadcast->inRoom = $answer;
    $before = ($this->remaining)();
    Event::fake([SessionDelivered::class, SessionCompleted::class]);

    $held = teachByBeats();
    // The hourly sweep meets it again and decides nothing — even when what the
    // question was asked about has changed since.
    Attendance::query()->where('class_session_id', $held->getKey())->update(['stay_seconds' => 0]);
    app(CloseClassSession::class)->handle($held->fresh());

    expect($held->awaitsDeliveryReview())->toBeTrue()
        ->and($held->status)->toBe(ClassSessionStatus::Live)
        ->and($held->room_closed_at)->not->toBeNull()
        ->and($held->fresh()->attended_seats)->toBeNull()
        ->and(($this->remaining)())->toBe($before);

    Event::assertNotDispatched(SessionDelivered::class);
    Event::assertNotDispatched(SessionCompleted::class);
})->with(['not in the room' => [false], 'the service is down' => [null]]);

it('never asks the service about a student', function (): void {
    $this->broadcast->inRoom = false;
    Sanctum::actingAs($this->owner);
    $this->postJson("/api/v1/class-sessions/{$this->session->uuid}/join")->assertOk();

    Sanctum::actingAs($this->student);
    $this->postJson("/api/v1/class-sessions/{$this->session->uuid}/presence")->assertOk();

    expect($this->broadcast->inRoomAsked)->toBe(0);
});

it('charges and pays once when the platform accepts it', function (): void {
    $this->broadcast->inRoom = false;
    $before = ($this->remaining)();
    $held = teachByBeats();

    // The frozen credit waits with the lesson however long the decision takes.
    $this->travel(2)->days();
    app()->call([new SweepStaleCreditHoldsJob, 'handle']);
    expect(DB::table('credit_holds')->whereNull('settled_at')->count())->toBe(1);

    $done = app(DecideDeliveryReview::class)->handle($held, $this->officer, true);

    expect($done->status)->toBe(ClassSessionStatus::Completed)
        ->and($done->delivered_at)->not->toBeNull()
        ->and((int) $done->fresh()->charged_seats)->toBe(1)
        ->and(($this->remaining)())->toBe($before - 1)
        ->and(DB::table('teaching_units')->where('class_session_id', $held->getKey())->count())->toBe(1);

    // From the stale copy a second officer still has open.
    expect(fn () => app(DecideDeliveryReview::class)->handle($held, $this->officer, false, 'متأخّر'))
        ->toThrow(DomainException::class);
    expect(($this->remaining)())->toBe($before - 1);
});

it('charges nobody and pays nobody when the platform refuses it', function (): void {
    $this->broadcast->inRoom = false;
    $before = ($this->remaining)();
    $held = teachByBeats();

    expect(fn () => app(DecideDeliveryReview::class)->handle($held, $this->officer, false, ' '))
        ->toThrow(DomainException::class);

    $done = app(DecideDeliveryReview::class)->handle($held, $this->officer, false, 'لم يدخل المدرّس');

    expect($done->status)->toBe(ClassSessionStatus::Completed)
        ->and($done->delivered_at)->toBeNull()
        ->and(($this->remaining)())->toBe($before)
        ->and(DB::table('credit_holds')->whereNull('settled_at')->count())->toBe(0)
        ->and(DB::table('teaching_units')->where('class_session_id', $held->getKey())->count())->toBe(0);
});

it('lets nobody decide their own lesson', function (): void {
    $this->broadcast->inRoom = false;
    $held = teachByBeats();
    $this->owner->forceFill(['is_super_admin' => true])->save();

    expect(fn () => app(DecideDeliveryReview::class)->handle($held, $this->owner, true))
        ->toThrow(DomainException::class);
    expect($held->fresh()->awaitsDeliveryReview())->toBeTrue();
});

it('shows the queue across workspaces to the officer and to nobody else', function (): void {
    $this->broadcast->inRoom = false;
    $held = teachByBeats();

    // An officer who owns another workspace still sees this one.
    [$other] = $this->createWorkspaceWithOwner(['name' => 'أكاديمية أخرى']);
    $this->officer->forceFill(['last_workspace_id' => $other->getKey()])->save();
    $this->setCurrentWorkspace($other, $this->officer);
    $this->actingAs($this->officer);

    expect(ReviewUnprovenSessions::getNavigationBadge())->toBe('1');

    Livewire::test(ReviewUnprovenSessions::class)
        ->assertCanSeeTableRecords([$held])
        ->assertSee('لم يحضر أحد')
        ->callTableAction('accept', $held);

    expect($held->fresh()->delivered_at)->not->toBeNull()
        ->and(ReviewUnprovenSessions::getNavigationBadge())->toBeNull();

    $this->setCurrentWorkspace($this->workspace, $this->owner);
    $this->actingAs($this->owner);
    expect(ReviewUnprovenSessions::canAccess())->toBeFalse();
});

it('is seen by one host of the two who stayed, and that is enough', function (): void {
    $this->broadcast->inRoom = false;
    $held = teachByBeats();
    ClassSession::query()->whereKey($held->getKey())->update(['delivery_review_requested_at' => null]);
    Attendance::query()->where('student_user_id', $this->owner->getKey())
        ->update(['broadcast_seen_at' => now()]);

    expect(app(CloseClassSession::class)->handle($held->fresh())->delivered_at)->not->toBeNull();
});

/*
| Whoever the room's door admits as staff is asked about, and whoever it refuses
| never beats at all — so nobody can teach a lesson that waits for want of a
| question.
*/
it('asks about every kind of host the door admits, and the door refuses the rest', function (): void {
    $teacher = $this->addWorkspaceMember($this->workspace, Roles::TEACHER);
    $assistant = $this->addWorkspaceMember($this->workspace, Roles::ASSISTANT_TEACHER);
    $this->appointAssistant($assistant, $teacher);

    $this->session->teacherProfile->forceFill(['user_id' => $teacher->getKey()])->save();
    $url = "/api/v1/class-sessions/{$this->session->uuid}/presence";
    $this->travelTo($this->session->refresh()->starts_at->addMinute());

    $beat = function (User $user) use ($url) {
        $this->setCurrentWorkspace($this->workspace, $user);
        Sanctum::actingAs($user->fresh());

        return $this->postJson($url);
    };
    $seen = fn (User $user) => Attendance::query()->withoutWorkspaceScope()
        ->where('class_session_id', $this->session->getKey())
        ->where('student_user_id', $user->getKey())
        ->value('broadcast_seen_at');

    // The course is still the owner's; the assistant holds no hosting permission.
    $beat($teacher)->assertForbidden();
    $beat($assistant)->assertForbidden();

    $this->course->forceFill(['teacher_user_id' => $teacher->getKey()])->save();
    $this->setCurrentWorkspace($this->workspace, $assistant);
    $assistant->givePermissionTo(Permissions::SESSIONS_HOST);

    // A real request starts with no remembered scope; two in one test share it.
    $this->app->forgetScopedInstances();

    // Joining is what opens the broadcast room.
    $this->setCurrentWorkspace($this->workspace, $teacher);
    Sanctum::actingAs($teacher->fresh());
    $this->postJson("/api/v1/class-sessions/{$this->session->uuid}/join")->assertOk();

    $beat($teacher)->assertOk();
    $beat($assistant)->assertOk();

    expect($seen($teacher))->not->toBeNull()
        ->and($seen($assistant))->not->toBeNull();
});

it('tells the officer a lesson is waiting, once, with a link to the queue', function (): void {
    $this->broadcast->inRoom = false;
    $this->seed(RolesAndPermissionsSeeder::class);
    $finance = $this->confirmTwoFactor(makePlatformStaff(Roles::FINANCE_ADMIN));

    $session = teachByBeats();
    app(CloseClassSession::class)->handle($session->fresh());

    $notices = fn (User $user) => Notification::query()->withoutGlobalScopes()
        ->where('recipient_user_id', $user->getKey())
        ->where('type', NotificationType::DeliveryReviewPending->value)
        ->get();

    expect($notices($finance))->toHaveCount(1)
        ->and($notices($finance)->first()->body)->toContain($this->course->title)->toContain($this->owner->name)
        ->and($notices($finance)->first()->action_url)->toBe('/admin/review-unproven-sessions')
        // An officer holds the queue, so the platform operator is not pinged too.
        ->and($notices($this->officer))->toHaveCount(0);

    $this->actingAs($finance);
    expect(ReviewUnprovenSessions::getNavigationBadge())->toBe('1');
});

it('tells the super admin when no officer holds the queue', function (): void {
    $this->broadcast->inRoom = null;

    teachByBeats();

    expect(Notification::query()->withoutGlobalScopes()
        ->where('recipient_user_id', $this->officer->getKey())
        ->where('type', NotificationType::DeliveryReviewPending->value)
        ->count())->toBe(1);
});
