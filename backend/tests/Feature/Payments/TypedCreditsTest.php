<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\LiveSessions\Enums\BookingStatus;
use App\Modules\LiveSessions\Enums\ClassSessionType;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\LiveSessions\Models\SessionBooking;
use App\Modules\LiveSessions\Support\BookingEligibility;
use App\Modules\Payments\Actions\ApproveOrder;
use App\Modules\Payments\Actions\ChargeSessionSeats;
use App\Modules\Payments\Actions\CountWithheldStudents;
use App\Modules\Payments\Actions\SetCreditLimit;
use App\Modules\Payments\Actions\UnlockSessionContent;
use App\Modules\Payments\Enums\BillingMode;
use App\Modules\Payments\Enums\CreditSessionType;
use App\Modules\Payments\Events\AccessWithheld;
use App\Modules\Payments\Events\BalanceThresholdCrossed;
use App\Modules\Payments\Exceptions\InsufficientCreditsException;
use App\Modules\Payments\Jobs\ReconcileCreditBalancesJob;
use App\Modules\Payments\Models\CreditBalance;
use App\Modules\Payments\Models\CreditPackage;
use App\Modules\Payments\Models\CreditReconciliationRun;
use App\Modules\Payments\Models\CreditTransaction;
use App\Modules\Payments\Models\Order;
use App\Modules\Payments\Models\TermsConsent;
use App\Modules\Payments\Support\BillingSettings;
use App\Modules\Payments\Support\CreditAccounts;
use App\Modules\Tenancy\Support\Roles;
use App\Shared\Contracts\AccountStanding;
use App\Shared\Contracts\SessionCreditHolds;
use App\Shared\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;

/*
| Spec 044 — a credit pays for the kind of lesson it was bought for, and the
| credit sold before that still pays for both.
*/

beforeEach(function (): void {
    config(['billing.typed_credits' => true]);

    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->course = billingCourse($this->workspace);
    $this->student = User::factory()->create();
    $this->createEnrollment($this->workspace, $this->course, $this->student);
    $this->holds = app(SessionCreditHolds::class);
});

/** A row of the given type holding the given credits. */
function typedCredits(string $type, int $credits): CreditBalance
{
    $row = billingBalance(test()->workspace, test()->student, test()->course, CreditSessionType::from($type));

    if ($credits > 0) {
        grantCredits($row, $credits, 'typed-'.$type.$credits.uniqid());
    } elseif ($credits < 0) {
        consumeCredits($row, -$credits);
    }

    return $row->refresh();
}

function typedSession(string $type): ClassSession
{
    $test = test();

    return app(WorkspaceContext::class)->forWorkspace($test->workspace, fn (): ClassSession => ClassSession::factory()->create([
        'workspace_id' => $test->workspace->getKey(),
        'course_id' => $test->course->getKey(),
        'type' => $type,
        'seats_total' => $type === 'group' ? 5 : 1,
        'starts_at' => CarbonImmutable::now()->addDay(),
        'ends_at' => CarbonImmutable::now()->addDay()->addHour(),
    ]));
}

function freezeSeat(ClassSession $session): bool
{
    return test()->holds->place(
        test()->student,
        (int) $session->getKey(),
        (int) test()->course->getKey(),
        (int) test()->workspace->getKey(),
    )->granted;
}

function chargeSeat(ClassSession $session): void
{
    $test = test();

    app(WorkspaceContext::class)->forWorkspace($test->workspace, function () use ($test, $session): void {
        SessionBooking::query()->firstOrCreate(
            ['class_session_id' => $session->getKey(), 'student_user_id' => $test->student->getKey()],
            ['workspace_id' => $test->workspace->getKey(), 'status' => BookingStatus::Booked, 'is_billable' => true, 'booked_at' => now()],
        );
        $session->forceFill(['delivered_at' => now(), 'charged_at' => null])->save();

        app(ChargeSessionSeats::class)->handle($session->refresh(), 1);
    });
}

/** @return array<string, int> remaining by type */
function remainingByType(): array
{
    return app(CreditAccounts::class)->creditsFor(test()->student, (int) test()->course->getKey())->rows
        ->mapWithKeys(fn (CreditBalance $row): array => [$row->session_type->value => $row->remaining_credits])
        ->all();
}

/** A workspace that lets this student owe, up to a ceiling. */
function allowDeferral(int $ceiling): void
{
    $test = test();
    app(BillingSettings::class)->save($test->workspace, ['mode' => BillingMode::Hybrid->value]);
    TermsConsent::factory()->create(['user_id' => $test->student->getKey(), 'student_user_id' => $test->student->getKey()]);
    app(SetCreditLimit::class)->handle(
        app(CreditAccounts::class)->creditsFor($test->student, (int) $test->course->getKey())->rows->first(),
        $ceiling,
        'اختبار',
    );
}

it('books a one-to-one lesson only with credit that pays for one', function (): void {
    typedCredits('group', 8);

    expect(freezeSeat(typedSession('group')))->toBeTrue()
        ->and(freezeSeat(typedSession('individual')))->toBeFalse()
        ->and(app(AccountStanding::class)->refusalFor($this->student, (int) $this->course->getKey(), 'individual'))
        ->toBe(['withheld' => true, 'credits_needed' => 1, 'other_type' => true])
        ->and(app(AccountStanding::class)->isWithheld($this->student, (int) $this->course->getKey()))->toBeFalse();
});

it('tells a student with the other kind of credit which kind the lesson needs', function (): void {
    typedCredits('group', 8);

    expect(app(BookingEligibility::class)->refusalReason(typedSession('individual'), $this->student))
        ->toContain('للحصص الجماعية')
        ->toContain('من رصيد الحصص الفردية')
        ->toContain('صفحة الأرصدة');
});

it('credits an approved package to the kind of lesson it was sold for', function (): void {
    $this->course = courseWithRate((int) $this->workspace->getKey());
    $this->createEnrollment($this->workspace, $this->course, $this->student);
    $package = CreditPackage::factory()->create(['credits' => 4, 'session_type' => ClassSessionType::Individual]);

    Sanctum::actingAs($this->student);
    $order = $this->postJson('/api/v1/billing/purchases', ['course' => $this->course->uuid, 'package' => $package->uuid])
        ->assertCreated()
        ->json('order');

    app(ApproveOrder::class)->handle(
        receiptUploaded(Order::query()->withoutWorkspaceScope()->where('uuid', $order)->firstOrFail()),
        makePlatformStaff(Roles::FINANCE_ADMIN),
    );

    expect(remainingByType())->toBe(['individual' => 4])
        ->and(freezeSeat(typedSession('group')))->toBeFalse()
        ->and(freezeSeat(typedSession('individual')))->toBeTrue();
});

it('spends the lesson type first and the old credit after it', function (): void {
    typedCredits('any', 1);
    typedCredits('group', 1);

    foreach (range(1, 2) as $ignored) {
        $session = typedSession('group');
        expect(freezeSeat($session))->toBeTrue();
        chargeSeat($session);
        $seen[] = remainingByType();
    }

    expect($seen)->toBe([['any' => 1, 'group' => 0], ['any' => 0, 'group' => 0]])
        ->and(freezeSeat(typedSession('group')))->toBeFalse();
});

it('lets the student into the lesson their last credit booked', function (string $type): void {
    typedCredits($type, 1);
    freezeSeat(typedSession('group'));

    expect(app(AccountStanding::class)->refusalFor($this->student, (int) $this->course->getKey(), 'group')['withheld'])->toBeFalse()
        ->and($this->holds->availableFor($this->student, (int) $this->course->getKey(), 'group'))->toBe(0);
})->with(['any', 'group']);

it('charges a seat once, on the row it was frozen on, however late or often it runs', function (): void {
    typedCredits('any', 1);
    $session = typedSession('group');
    freezeSeat($session);
    typedCredits('group', 3);

    // The sweep gave the freeze back before the charge arrived.
    $this->holds->release((int) $session->getKey());

    chargeSeat($session);
    chargeSeat($session);

    expect(remainingByType())->toBe(['any' => 0, 'group' => 3])
        ->and(CreditTransaction::query()->withoutWorkspaceScope()->where('source_type', 'class_session')->count())->toBe(1);
});

it('charges a seat that was never frozen to credit the student has, not to a debt', function (): void {
    typedCredits('any', 5);
    chargeSeat(typedSession('group'));

    expect(remainingByType())->toBe(['any' => 4]);
});

it('charges a never-frozen seat once when the run is repeated', function (): void {
    typedCredits('any', 1);
    $session = typedSession('group');

    chargeSeat($session);
    chargeSeat($session);

    expect(remainingByType())->toBe(['any' => 0]);
});

it('shares one ceiling between the types', function (): void {
    typedCredits('group', 0);
    allowDeferral(1);

    expect(freezeSeat(typedSession('group')))->toBeTrue()
        ->and(freezeSeat(typedSession('individual')))->toBeFalse()
        ->and(freezeSeat(typedSession('group')))->toBeFalse();
});

it('pays an old debt from a new purchase, and never one type from the other', function (): void {
    typedCredits('any', -3);
    typedCredits('individual', -1);
    typedCredits('group', 8);

    expect(remainingByType())->toBe(['any' => 0, 'individual' => -1, 'group' => 5]);
});

it('pays no more of the old debt than was bought', function (): void {
    typedCredits('any', -5);
    typedCredits('group', 4);

    expect(remainingByType())->toBe(['any' => -1, 'group' => 0]);
});

it('pays a debt with the credit a released seat gives back', function (): void {
    typedCredits('group', 1);
    $session = typedSession('group');
    freezeSeat($session);
    typedCredits('any', -1);

    expect(remainingByType())->toBe(['group' => 1, 'any' => -1]);

    $this->holds->release((int) $session->getKey());

    expect(remainingByType())->toBe(['group' => 0, 'any' => 0]);
});

it('does not say a student is running low, or withheld, while other credit still pays', function (): void {
    typedCredits('any', 1);
    typedCredits('group', 8);
    Event::fake([BalanceThresholdCrossed::class, AccessWithheld::class]);

    $row = billingBalance($this->workspace, $this->student, $this->course);
    consumeCredits($row, 1);

    expect($row->getAttribute('crossed_tier'))->toBeNull()
        ->and(app(WorkspaceContext::class)->forWorkspace($this->workspace, fn (): int => app(CountWithheldStudents::class)->handle($this->workspace)))->toBe(0)
        ->and(app(AccountStanding::class)->withheldCourseIdsFor($this->student))->toBe([]);
});

it('opens missed content with its own type or the old credit only', function (): void {
    typedCredits('individual', 2);
    $session = typedSession('group');

    expect(fn () => app(UnlockSessionContent::class)->handle($this->student, $session))
        ->toThrow(InsufficientCreditsException::class);

    typedCredits('any', 1);
    app(UnlockSessionContent::class)->handle($this->student, $session);

    expect(remainingByType()['any'])->toBe(0)->and(remainingByType()['individual'])->toBe(2);
});

it('shows the student one card per course with what each type can book', function (): void {
    typedCredits('any', 5);
    typedCredits('group', 8);
    Sanctum::actingAs($this->student);

    $this->getJson('/api/v1/billing/balance')
        ->assertOk()
        ->assertJsonCount(1)
        ->assertJsonPath('0.remaining_credits', 13)
        ->assertJsonPath('0.available_credits', 13)
        ->assertJsonPath('0.by_type', ['individual' => 5, 'group' => 13]);
});

it('creates no typed row while the first release is out', function (): void {
    config(['billing.typed_credits' => false]);

    typedCredits('group', 4);

    expect(remainingByType())->toBe(['any' => 4]);
});

it('keeps the books whole through any order of buying, booking and teaching', function (): void {
    mt_srand(44);
    $types = ['any', 'individual', 'group'];
    $open = [];

    foreach (range(1, 60) as $ignored) {
        match (mt_rand(0, 3)) {
            0 => typedCredits($types[mt_rand(0, 2)], mt_rand(1, 3)),
            1 => $open[] = tap(typedSession($types[mt_rand(1, 2)]), fn (ClassSession $session) => freezeSeat($session)),
            2 => $open === [] ? null : chargeSeat(array_shift($open)),
            3 => $open === [] ? null : $this->holds->release((int) array_pop($open)->getKey()),
        };
    }

    foreach (remainingByType() as $type => $remaining) {
        $row = billingBalance($this->workspace, $this->student, $this->course, CreditSessionType::from($type));

        expect((int) $row->transactions()->withoutWorkspaceScope()->sum('credits'))->toBe($remaining)
            ->and((int) $row->lots()->withoutWorkspaceScope()->sum('credits_remaining'))->toBe(max(0, $remaining))
            ->and($row->purchased_credits - $row->consumed_credits)->toBe($remaining);
    }

    app(ReconcileCreditBalancesJob::class)->handle();
    expect(CreditReconciliationRun::query()->latest('id')->first()?->findings)->toBe([]);

    // A transfer moves credit and makes none.
    expect((int) CreditTransaction::query()->withoutWorkspaceScope()->where('type', 'transfer')->sum('credits'))->toBe(0);
});
