<?php

declare(strict_types=1);

use App\Modules\LiveSessions\Enums\ClassSessionType;
use App\Modules\LiveSessions\Events\SessionDelivered;
use App\Modules\LiveSessions\Models\Attendance;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\LiveSessions\Models\SessionBooking;
use App\Modules\Marketplace\Models\TeacherProfile;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Notifications\Support\NotificationType;
use App\Modules\Settlement\Actions\DecideHeldUnit;
use App\Modules\Settlement\Actions\ReverseTeachingUnit;
use App\Modules\Settlement\Enums\TeachingUnitStatus;
use App\Modules\Settlement\Filament\Pages\ReviewHeldUnits;
use App\Modules\Settlement\Jobs\ReleasePendingUnitsJob;
use App\Modules\Settlement\Models\LedgerEntry;
use App\Modules\Settlement\Models\SettlementRate;
use App\Modules\Settlement\Models\TeachingUnit;
use App\Modules\Tenancy\Support\PlatformSettings;
use App\Modules\Tenancy\Support\Roles;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;

/*
| A subscriber's month is one price, so a teacher's own timetable may not decide
| what it pays out. Held, never lost: an officer answers.
*/

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    PlatformSettings::set('settlement.required_package_components', []);

    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($this->workspace, $this->owner);
    $this->teacher = TeacherProfile::factory()->create(['user_id' => $this->owner->getKey()]);
    SettlementRate::factory()->group()->create(['teacher_profile_id' => $this->teacher->getKey(), 'amount_minor' => 2500]);
    $this->student = $this->addWorkspaceMember($this->workspace, Roles::STUDENT);
    $this->setCurrentWorkspace($this->workspace, $this->owner);
    $this->finance = $this->confirmTwoFactor(makePlatformStaff(Roles::FINANCE_ADMIN));
});

/** One delivered lesson the student was in, and the unit it wrote. */
function heldPayLesson(int $minutes, bool $subscriber = true, int $daysAgo = 0): TeachingUnit
{
    $test = test();
    $at = now()->subDays($daysAgo);

    $session = ClassSession::factory()->create([
        'teacher_profile_id' => $test->teacher->getKey(),
        'type' => ClassSessionType::Group,
        'starts_at' => $at,
        'ends_at' => $at->copy()->addMinutes($minutes),
        'duration_minutes' => $minutes,
    ]);
    $session->forceFill(['delivered_at' => $at])->save();

    $seat = ['class_session_id' => $session->getKey(), 'student_user_id' => $test->student->getKey(), 'workspace_id' => $test->workspace->getKey()];
    SessionBooking::query()->create([...$seat, 'status' => 'booked', 'is_billable' => true, 'booked_at' => $at]);
    (new Attendance)->forceFill([...$seat, 'status' => 'present', 'auto_status' => 'present', 'source' => 'automatic', 'first_joined_at' => $at, 'stay_seconds' => 60])->save();

    SessionDelivered::dispatch($session->refresh(), 1, $subscriber ? [(int) $test->student->getKey()] : []);

    return TeachingUnit::query()->withoutWorkspaceScope()->where('class_session_id', $session->getKey())->firstOrFail();
}

function heldPayBalance(): int
{
    return (int) LedgerEntry::query()->withoutWorkspaceScope()->sum('amount_minor');
}

it('holds a subscriber seat in a short lesson, and only that seat', function (): void {
    expect(heldPayLesson(29)->status)->toBe(TeachingUnitStatus::Disputed)
        ->and(heldPayBalance())->toBe(0)
        ->and(heldPayLesson(30)->status)->toBe(TeachingUnitStatus::Accrued)
        ->and(heldPayLesson(10, subscriber: false)->status)->toBe(TeachingUnitStatus::Accrued)
        ->and(heldPayBalance())->toBe(5000);
});

it('holds the seat past the month\'s count, and counts thirty days only', function (): void {
    PlatformSettings::set('settlement.subscriber_sessions_per_30_days', 2);

    heldPayLesson(60, daysAgo: 40);
    heldPayLesson(60, daysAgo: 5);

    expect(heldPayLesson(60, daysAgo: 4)->status)->toBe(TeachingUnitStatus::Accrued)
        ->and(heldPayLesson(60)->status)->toBe(TeachingUnitStatus::Disputed);
});

it('pays an accepted seat once, and a refused one never', function (): void {
    $accepted = heldPayLesson(10);
    $refused = heldPayLesson(10);

    $this->actingAs($this->finance);
    expect(ReviewHeldUnits::getNavigationBadge())->toBe('2');

    Livewire::test(ReviewHeldUnits::class)
        ->assertCanSeeTableRecords([$accepted, $refused])
        ->callTableAction('accept', $accepted)
        ->callTableAction('refuse', $refused, ['note' => 'حصة لم تكتمل'])
        ->assertDispatched('refresh-sidebar');

    expect(ReviewHeldUnits::getNavigationBadge())->toBeNull()
        ->and(app(DecideHeldUnit::class)->handle($accepted, $this->finance, false, 'متأخر'))->toBeFalse();

    dispatch_sync(new ReleasePendingUnitsJob);
    dispatch_sync(new ReleasePendingUnitsJob);

    expect(heldPayBalance())->toBe(2500)
        ->and($accepted->fresh()->status)->toBe(TeachingUnitStatus::Accrued)
        ->and($refused->fresh()->amount_minor)->toBe(0)
        ->and($refused->fresh()->pending_reason)->toContain('حصة لم تكتمل');
});

it('answers a whole selection at once', function (): void {
    $units = [heldPayLesson(10), heldPayLesson(10)];
    $this->actingAs($this->finance);

    Livewire::test(ReviewHeldUnits::class)->callTableBulkAction('acceptSelected', $units);

    expect(ReviewHeldUnits::pendingCount())->toBe(0);
});

it('takes nothing from the ledger when a held seat is corrected', function (): void {
    $unit = heldPayLesson(10);

    app(ReverseTeachingUnit::class)->handle($unit, 'أُلغي');

    expect(heldPayBalance())->toBe(0)
        ->and(TeachingUnit::query()->withoutWorkspaceScope()->count())->toBe(1)
        ->and($unit->fresh()->amount_minor)->toBe(0);
});

it('is the platform\'s decision, and the platform hears of it once', function (): void {
    $unit = heldPayLesson(10);
    heldPayLesson(10);

    $notices = Notification::query()->withoutGlobalScopes()->where('type', NotificationType::HeldPayPending->value)->get();

    expect($notices)->toHaveCount(1)
        ->and($notices->first()->recipient_user_id)->toBe($this->finance->getKey())
        ->and($notices->first()->action_url)->toBe('/admin/review-held-units')
        ->and(fn () => app(DecideHeldUnit::class)->handle($unit, $this->owner, true))->toThrow(AuthorizationException::class);

    // The queue is still unanswered a day later, and new pay joins it.
    $this->travel(25)->hours();
    heldPayLesson(10);
    expect(Notification::query()->withoutGlobalScopes()->where('type', NotificationType::HeldPayPending->value)->count())->toBe(2);

    $this->actingAs($this->owner);
    expect(ReviewHeldUnits::canAccess())->toBeFalse();
});
