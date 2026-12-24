<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Models\User;
use App\Modules\Courses\Models\Course;
use App\Modules\LiveSessions\Enums\BookingStatus;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\LiveSessions\Models\SessionBooking;
use App\Modules\Payments\Actions\PlaceCreditHold;
use App\Modules\Payments\Actions\SettleCreditHold;
use App\Modules\Payments\Enums\CreditSessionType;
use App\Modules\Payments\Models\CreditHold;
use App\Shared\Contracts\SessionCreditHolds;
use App\Shared\Data\CreditHoldResult;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * ٠٣٥ — الجانبُ الذي يعرفُ الفوترة، من العقدِ الذي لا يعرفُها.
 *
 * Bound `scoped()` in this module's provider, for the two OPPOSITE reasons
 * written above the binding beside it: not `bind()`, because the hold is asked
 * once per booking and read once per session card; and not `singleton()`,
 * because a worker's container outlives the job and this class reads billing
 * settings that an operator changes while the worker is running.
 *
 * @see SessionCreditHolds for why this is a contract and not a query
 */
class EloquentSessionCreditHolds implements SessionCreditHolds
{
    public function __construct(
        private readonly CreditAccounts $accounts,
        private readonly PlaceCreditHold $place,
        private readonly SettleCreditHold $settle,
        private readonly SubscriptionEligibility $subscriptions,
        private readonly CreditLedger $ledger,
        private readonly BillingSettings $settings,
    ) {}

    public function place(User $student, int $classSessionId, int $courseId, int $workspaceId): CreditHoldResult
    {
        $course = Course::query()->withoutWorkspaceScope()->find($courseId);

        if ($course === null) {
            // No course, no balance to freeze against. Granted rather than
            // refused: a session with no course charges nobody either, so
            // refusing here would close the seat over an accounting absence.
            return new CreditHoldResult(granted: true);
        }

        /*
        | ⛔ A SUBSCRIBER FREEZES NOTHING, AND THIS IS THE SAME SEAM THAT WAIVES
        | THEIR WITHHOLDING (٠١١ · FR-026 · FR-028).
        |
        | `ClaimSubscriptionSeats` passes `subscriptionCovered: true` and that is
        | the deliberate branch T059 asks for — but it covers the AUTOMATION
        | alone. A subscriber who presses «احجز» on a session themselves reaches
        | `BookSeat::handle()` directly, and their credit balance is legitimately
        | zero and stays zero because their seats cost nothing: a hold there
        | refuses the very first booking of a month they have paid for, which is
        | word for word the defect `EloquentAccountStanding::isWithheld()` has a
        | paragraph about.
        |
        | Asked through `SubscriptionEligibility::coversCourse()` — the one
        | spelling — rather than re-derived, because a second answer to «is this
        | covered» would waive one door and refuse the other.
        */
        // ⛔ With the seat's room size and date (2026-09-23): asked course-level on
        // `now()`, a group-only plan waived the hold on a one-to-one seat, and a
        // plan ending on the 30th waived it on a seat dated the 5th.
        $session = ClassSession::query()->withoutWorkspaceScope()->find($classSessionId);

        if ($this->subscriptions->coversCourse(
            (int) $student->getKey(),
            $courseId,
            $session?->starts_at,
            $session?->type?->value,
            $session?->cohort_id,
        )) {
            return new CreditHoldResult(granted: true);
        }

        /*
        | ⛔ NO BALANCE ROW MEANS THERE IS NOTHING TO FREEZE, AND MINTING ONE HERE
        | INVENTED A SECOND ANSWER TO A QUESTION THE PRODUCT ALREADY ANSWERS.
        |
        | `balanceFor()` is a `firstOrCreate`, so asking it turned every student
        | who had never bought anything into a row at zero — and the hold then
        | compared that zero against the floor and refused them. In a workspace
        | that collects cash by hand that is «رصيدك لا يكفي» to somebody whose
        | teacher takes the money in an envelope, on their FIRST EVER booking.
        | Measured: nine existing cases across three files, and every one of them
        | was right.
        |
        | The existing spelling of this is `EloquentAccountStanding::isWithheld()`,
        | which on a missing row falls through to `prepaidWithNoBalance()` — the
        | student is refused only where the mode forbids deferral — and that
        | refusal happens UPSTREAM of this call, with a sentence naming a number
        | and a way to pay. So by the time a booking reaches here with no row, the
        | product has already decided it is allowed, and the one thing this guard
        | exists for cannot apply: you cannot double-spend a credit that does not
        | exist. A funded student always has a row, which is where the arithmetic
        | bites.
        |
        | ⚠️ AND IT IS ALSO A READ THAT MUST NOT WRITE, for the reason
        | `heldFor()` one method below says in as many words.
        */
        $type = CreditSessionType::forSession($session?->type);

        $placed = DB::transaction(function () use ($student, $course, $courseId, $classSessionId, $type): ?bool {
            $credits = $this->accounts->creditsFor($student, $courseId, lock: true);

            return $credits->isEmpty() ? null : $this->freeze($student, $course, $credits, $type, $classSessionId);
        });

        if ($placed === null) {
            return $this->unpaidRoomLeft($student, $course, $classSessionId)
                ? new CreditHoldResult(granted: true)
                : CreditHoldResult::refused(availableCredits: 0, firstReleaseAt: null);
        }

        if ($placed) {
            return new CreditHoldResult(
                granted: true,
                availableCredits: $this->availableFor($student, $courseId, $type->value),
            );
        }

        $held = $this->heldFor($student, $courseId, $type->value);

        return CreditHoldResult::refused(
            availableCredits: $held['available'],
            firstReleaseAt: $held['first_release_at'],
        );
    }

    /**
     * Which row the seat is frozen on (spec 044): the lesson's own type, then the
     * old untyped credit, then on credit — from the type's row, as far as the one
     * ceiling the rows share still allows.
     *
     * Each step is `PlaceCreditHold`'s conditional UPDATE, so the row is tried and
     * not judged beforehand.
     */
    /**
     * A student with no balance row owes nothing and has nothing to freeze, so nothing
     * counted what they had booked: the whole timetable was open before the first
     * payment. They may hold this many coming lessons in one course until one is charged
     * (owner decision 2026-12-24) — unless the workspace only reminds at zero.
     */
    private const UNPAID_BOOKINGS = 4;

    private function unpaidRoomLeft(User $student, Course $course, int $classSessionId): bool
    {
        $workspace = $course->workspace;

        if ($workspace === null || ! $this->settings->zeroBalanceBehavior($workspace)->blocks()) {
            return true;
        }

        $coming = ClassSession::query()
            ->withoutWorkspaceScope()
            ->where('course_id', $course->getKey())
            ->whereKeyNot($classSessionId)
            ->where('ends_at', '>', now())
            ->whereIn('id', SessionBooking::query()
                ->withoutWorkspaceScope()
                ->where('student_user_id', $student->getKey())
                ->where('status', BookingStatus::Booked->value)
                ->select('class_session_id'))
            ->limit(50)
            ->get();

        return $coming->count() < self::UNPAID_BOOKINGS
            || $coming->reject(fn (ClassSession $session): bool => $this->subscriptions->coversCourse(
                (int) $student->getKey(),
                (int) $course->getKey(),
                $session->starts_at,
                $session->type->value,
                $session->cohort_id,
            ))->count() < self::UNPAID_BOOKINGS;
    }

    private function freeze(User $student, Course $course, CourseCredits $credits, CreditSessionType $type, int $sessionId): bool
    {
        foreach ($credits->payingRows($type) as $row) {
            if ($row->remaining_credits - $row->held_credits >= 1 && $this->place->handle($row, $sessionId, floor: 0)) {
                return true;
            }
        }

        $row = $this->accounts->balanceFor($student, $course, $type);

        return $this->place->handle(
            $row,
            $sessionId,
            floor: $this->ledger->floorForBalance($row) + $credits->ceilingUsedOutside($row),
        );
    }

    public function release(int $classSessionId, array $studentUserIds = []): int
    {
        return $this->settle->handle($classSessionId, CreditHold::OUTCOME_RELEASED, $studentUserIds);
    }

    /**
     * ⚠️ `withoutWorkspaceScope()` WITH THE OWNERSHIP PREDICATE WRITTEN OUT, and
     * the scope is no guard here in either direction: for a student who
     * registered themselves it is inert (their context is null), and for one who
     * carries a `last_workspace_id` — and `workspace_members` really does hold
     * student rows — it bites the WRONG way and hides a hold placed with another
     * teacher.
     *
     * @return array{held: int, available: int, first_release_at: string|null}
     */
    public function heldFor(User $student, int $courseId, ?string $sessionType = null): array
    {
        $rows = CreditHold::query()
            ->withoutWorkspaceScope()
            ->join('credit_balances', 'credit_balances.id', '=', 'credit_holds.credit_balance_id')
            ->join('class_sessions', 'class_sessions.id', '=', 'credit_holds.class_session_id')
            ->where('credit_holds.student_user_id', $student->getKey())
            ->where('credit_balances.course_id', $courseId)
            // A freeze on the other type gives nothing back to this one.
            ->when($sessionType !== null, fn ($query) => $query->whereIn(
                'credit_balances.session_type',
                [$sessionType, CreditSessionType::Any->value],
            ))
            ->whereNull('credit_holds.settled_at')
            ->selectRaw('SUM(credit_holds.credits) AS held, MIN(class_sessions.ends_at) AS soonest')
            ->first();

        $soonest = $rows?->getAttribute('soonest');

        /*
        | ⛔ `DB::table`, NEVER `balanceFor()` — A READ MUST NOT WRITE. That
        | accessor is a `firstOrCreate`, so asking it here would mint a
        | `credit_balances` row for every student who merely LOOKED at a booking
        | refusal and never had a balance at all.
        |
        | ⚠️ AND IT IS ONE QUERY BECAUSE OF WHERE THIS IS CALLED FROM.
        | `BookingEligibility::openingRefusal()` runs inside the presence
        | heartbeat, whose budget is 15 against a steady state measured at 14 and
        | whose docblock says the ceiling is not raised. `unlockOfferFor()` reads
        | the same two columns the same way, one file over.
        |
        | Read from the balance rather than subtracted from the sum above:
        | `held_credits` is the counter every claim moves, and a total recomputed
        | from the hold rows would be a second answer that disagrees with the
        | floor the booking is actually judged against.
        */
        return [
            'held' => (int) ($rows?->getAttribute('held') ?? 0),
            'available' => $this->availableFor($student, $courseId, $sessionType),
            // ⚠️ THE SENTENCE, NOT DECORATION. «لا رصيد» with no date is a
            // refusal the student can do nothing with; the session's END is when
            // the hold is judged, so it is the honest answer to «when do I get
            // it back».
            'first_release_at' => $soonest instanceof DateTimeInterface
                ? $soonest->format(DateTimeInterface::ATOM)
                : (is_string($soonest) && $soonest !== ''
                    ? (date_create_immutable($soonest) ?: null)?->format(DateTimeInterface::ATOM)
                    : null),
        ];
    }

    public function availableFor(User $student, int $courseId, ?string $sessionType = null): int
    {
        // A read that never writes: a student with no row simply has nothing.
        return $this->accounts->creditsFor($student, $courseId)->availableFor(
            $sessionType === null ? null : CreditSessionType::forSession($sessionType),
        );
    }

    public function openHoldSessionIds(int $studentUserId, array $classSessionIds): array
    {
        if ($classSessionIds === []) {
            return [];
        }

        return array_values(array_unique(array_map(
            static fn (mixed $id): int => (int) $id,
            DB::table('credit_holds')
                ->where('student_user_id', $studentUserId)
                ->whereIn('class_session_id', $classSessionIds)
                ->whereNull('settled_at')
                ->pluck('class_session_id')
                ->all(),
        )));
    }
}
