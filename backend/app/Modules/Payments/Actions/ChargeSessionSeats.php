<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions;

use App\Models\User;
use App\Modules\Courses\Models\Course;
use App\Modules\LiveSessions\Enums\BookingStatus;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\Payments\Data\CreditMovement;
use App\Modules\Payments\Enums\CreditSessionType;
use App\Modules\Payments\Enums\CreditTransactionType;
use App\Modules\Payments\Events\CreditConsumed;
use App\Modules\Payments\Models\CreditBalance;
use App\Modules\Payments\Models\CreditHold;
use App\Modules\Payments\Models\CreditTransaction;
use App\Modules\Payments\Models\SessionUnlock;
use App\Modules\Payments\Models\Subscription;
use App\Modules\Payments\Support\BalanceAnnouncer;
use App\Modules\Payments\Support\CourseCredits;
use App\Modules\Payments\Support\CreditAccounts;
use App\Modules\Payments\Support\CreditLedger;
use App\Modules\Payments\Support\SubscriptionEligibility;
use App\Modules\Tenancy\Models\Workspace;
use App\Shared\Actions\Action;
use DomainException;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * One credit per frozen seat, for a session the teacher actually delivered.
 *
 * Reached only from `SessionDelivered`, which 005 fires solely when the teacher
 * joined, stayed long enough and the session ended normally. FR-024, FR-025أ and
 * FR-025ج are therefore conditions on FIRING THE EVENT, upstream — they are not
 * re-checked here, and a second copy of them would be a second thing to keep in
 * step.
 *
 * The seat count is the event's `billableSeats`: a fact about the moment the
 * cancellation window shut. The bookings are read for IDENTITY only, because a
 * ledger entry has to name whose seat it was. That split — and the refusal to
 * quietly prefer either number when they disagree — is the same rule the
 * teacher's side applies to the same event.
 *
 * ⚠️ Which is as close as this file may come to saying so. Naming the class over
 * there, even in a `{@see}`, becomes a real `use` statement the moment Pint's
 * fully_qualified_strict_types fixer runs, and ContextIsolationTest fails the
 * build over an import across this boundary — correctly. What a student pays and
 * what a teacher earns share one event and nothing else.
 *
 * ⛔ THAT PARAGRAPH SAID THE OPPOSITE UNTIL 2026-09-13, AND IT WAS RIGHT WHILE
 * ITS PREMISE HELD. It read: «ATTENDANCE IS NOT CONSULTED, ANYWHERE (FR-025د).
 * The seat is what was sold: the recording, the files and the homework reach the
 * student who did not show up, so `Absent` and `Excused` charge exactly like
 * `Present`. `Excused` is a pastoral mark, never a financial exemption
 * (FR-025ب).»
 *
 * 035 · FR-003 removes the premise: nothing of a session opens for somebody who
 * did not sit in it unless they consent to spend the credit. The moment the
 * absentee stops RECEIVING the hour, charging them for it stops being the same
 * transaction — so 014 · FR-025د and FR-025ب are both revoked, and the two
 * halves ship together or neither ships. Half of this change is a defect: cut
 * the access without cutting the charge and the student pays for an hour they
 * are then locked out of.
 *
 * ⚠️ WHAT IS CONSULTED IS THE FROZEN VERDICT, NEVER THE REGISTER'S `status`.
 * `CloseClassSession` decides per seat — stay against the bar, then four
 * exemptions over three of its own tables — and stamps
 * `attendances.credit_verdict_at` on the seats that pay. Re-deriving any of that
 * here would be two spellings of one question, which is this repository's most
 * expensive recurring defect.
 */
class ChargeSessionSeats extends Action
{
    public function __construct(
        private readonly CreditAccounts $accounts,
        private readonly CreditLedger $ledger,
        private readonly BalanceAnnouncer $announcer,
        private readonly SubscriptionEligibility $subscriptions,
        private readonly UnlockSessionContent $unlock,
        private readonly SettleCreditHold $settle,
    ) {}

    /** @return list<CreditTransaction> */
    public function handle(ClassSession $session, int $billableSeats): array
    {
        $course = $session->course;

        if ($course === null) {
            // A pre-Q-7 session in a multi-course workspace: the backfill left it
            // null rather than guessing, and a balance is held per (student,
            // course), so there is nothing to charge against.
            //
            // Stamped anyway. `charged_at` means "the charge ran to completion",
            // and leaving it null here would have the sweep pick this session up
            // every fifteen minutes for the life of the product.
            $this->stamp($session);

            return [];
        }

        $seatHolders = $this->seatHolders($session);

        if ($seatHolders === []) {
            /*
            | ٠٣٥ — AND ANY STRAGGLER FREEZE GOES BACK BEFORE THE STAMP.
            |
            | A hold should not be able to outlive its seat — every door that
            | releases a seat settles it — but this is the last moment anything
            | looks at this session, and after the stamp the sweep never returns
            | to it. Two statements on a path that almost never runs, against a
            | credit frozen for the life of the account if it ever does.
            |
            | The branch ABOVE this one needs no such line: a session with no
            | course never had a hold at all, because both writers skip it —
            | `BookSeat::freezeCredit()` and the adapter's own null-course arm.
            */
            $this->settle->handle((int) $session->getKey(), CreditHold::OUTCOME_RELEASED);

            // Nobody held a seat, so there is nothing to charge and nothing to
            // repair. Stamped, or the sweep picks this session up every fifteen
            // minutes for the life of the product.
            $this->stamp($session);

            return [];
        }

        /*
        | ⚠️ ZERO WITH SEAT HOLDERS PRESENT IS A MISSING FACT, NOT A FACT.
        |
        | `billable_seats` is nullable — written once, at the cancellation
        | deadline — and ChargeUnbilledDeliveriesJob coerces null to zero on the
        | way in. Zero is an honest reading of a SEAT COUNT; it is not an honest
        | reading of `charged_at`, which means "the charge ran to completion".
        |
        | This branch used to exit here with the stamp written, which took the
        | session out of the sweep — the only path that could ever have repaired
        | it — over a room of students nobody debited. And silently: the mismatch
        | warning below never ran, because this returned first. The nightly
        | reconciliation then reported that session every night, permanently,
        | with nothing anywhere able to clear it.
        |
        | So the seat holders win. They are the fact; the frozen count is an
        | optimisation of it, and a missing optimisation does not erase the fact.
        |
        | ⚠️ `Settlement\Actions\AccrueTeachingUnits` repeats this rule for the
        | teacher's side of the same hour (the isolation test forbids sharing
        | code across that line). Change one, change both — or the student pays
        | for a seat the teacher is paid «empty room» compensation for.
        */
        if ($billableSeats === 0) {
            Log::warning('006: charging a delivered session whose frozen seat count is missing', [
                'class_session_id' => $session->getKey(),
                'seat_holders' => count($seatHolders),
            ]);

            $billableSeats = count($seatHolders);
        }

        $mismatch = count($seatHolders) !== $billableSeats;

        if ($mismatch) {
            Log::warning('006: the frozen seat count disagrees with the bookings', [
                'class_session_id' => $session->getKey(),
                'billable_seats' => $billableSeats,
                'seat_holders' => count($seatHolders),
            ]);
        }

        /*
        | ⚠️ EVERY SHARED FACT IS READ ONCE FOR THE SESSION, NEVER ONCE PER SEAT.
        |
        | The exam window was already hoisted here; the billing mode, the
        | zero-balance behaviour, the workspace row itself and the terms consent
        | were not, and each of them was resolved inside the loop — three times
        | per seat for the workspace alone, once through the lazy relation, again
        | through `refresh()`, and again through the blocked check. Thirty
        | students in one class share all four facts, exactly as they share the
        | exam window.
        |
        | The before-state is therefore taken for the WHOLE ROOM in one bulk read,
        | and the flips are announced for the whole room afterwards. Both methods
        | already existed on the announcer — they were written for the exam-mode
        | window, which moves every balance in a workspace at once. This is the
        | same shape, one room smaller.
        */
        $type = CreditSessionType::forSession($session->type);
        $studentIds = array_map(static fn (User $student): int => (int) $student->getKey(), $seatHolders);
        $rows = $this->accounts->creditsForMany($studentIds, (int) $course->getKey());

        // A student who never held a balance here gets one before the loop, so the
        // charge always has a row to lock.
        foreach ($seatHolders as $student) {
            if (! $rows->has((int) $student->getKey())) {
                $rows->put(
                    (int) $student->getKey(),
                    new CourseCredits(new EloquentCollection([$this->accounts->balanceFor($student, $course, $type)])),
                );
            }
        }

        $balances = new EloquentCollection($rows->flatMap(fn (CourseCredits $credits) => $credits->rows)->all());

        // The row each seat was frozen on — the LAST freeze, settled or not: the
        // sweep releases a late one, and the credit it named is still what pays.
        $heldOn = DB::table('credit_holds')
            ->where('class_session_id', $session->getKey())
            ->whereIn('student_user_id', $studentIds)
            ->orderBy('id')
            ->pluck('credit_balance_id', 'student_user_id');

        /*
        | One Workspace instance, shared by every balance in the room.
        |
        | The ledger reads the alert thresholds off `$balance->workspace` while
        | ranking a crossing, and that relation is lazy — so without this line the
        | same row is SELECTed once per seat, at the exact moment the loop is
        | already at its most expensive. Set from the course, which was loaded
        | before any of this began.
        */
        $workspace = $course->workspace;

        if ($workspace !== null) {
            $balances->each(fn (CreditBalance $balance) => $balance->setRelation('workspace', $workspace));
        }

        $wasBlocked = $this->announcer->standingsFor($balances);

        /*
        | ⚠️ ONE READ FOR THE ROOM, NEVER ONE PER SEAT (011 · US4 · FR-028).
        |
        | A subscription is a pricing shape ABOVE the credit engine: the seat is
        | still recorded as consumed — `ReconcileCreditBalancesJob` counts one
        | consumption entry per seat of a charged session every night — but the
        | number consumed is ZERO, so no balance moves and no lot is drawn.
        | Skipping the entry instead would break that nightly invariant for every
        | subscribed student in the class, permanently, with the ledger and the
        | balances still agreeing perfectly.
        |
        | The course, the workspace, the room size and the moment are facts about
        | the SESSION; this file has already had to learn that lesson three times
        | (the exam window, the billing mode, the workspace row), and a per-seat
        | lookup here would be the same N+1 wearing a fourth face.
        */
        $covered = $this->subscriptions->coveringSessionFor(
            $studentIds,
            $session,
        );

        /*
        | 035 · T032 — the frozen verdict, read ONCE for the session and passed
        | down exactly as `$covered` is.
        |
        | ⛔ READ FRESH FROM THE ROW, never from `$session` and never from the
        | event. `SessionDelivered` carries `Dispatchable` and NOT
        | `SerializesModels`, so a queued listener unserializes the model's
        | attributes as they stood AT DISPATCH — and the conditional UPDATE that
        | froze the verdict ran after the model was built. Read the model and
        | this branch sees null for ever: every session falls back to the
        | pre-035 rule, permanently, while `ChargeUnbilledDeliveriesJob`
        | re-fetches and answers correctly. Two answers to one question, and the
        | wrong one is the default.
        |
        | ⚠️ A GENUINELY NULL `attended_seats` IS STILL THE FALLBACK, and that is
        | not laziness. `scripts/deploy.sh` raises the containers before it runs
        | the migrations, and Eloquent returns null for a column that does not
        | exist rather than throwing — so during that window every seat must be
        | charged, which is the rule that really was in force when those sessions
        | were delivered. One guard closes the deploy window and the backlog
        | before it.
        */
        $frozen = DB::table('class_sessions')
            ->where('id', $session->getKey())
            ->value('attended_seats');

        $chargedSeatIds = $frozen === null
            ? null
            : DB::table('attendances')
                ->where('class_session_id', $session->getKey())
                ->whereNotNull('credit_verdict_at')
                ->pluck('student_user_id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

        /*
        | ٠٣٥ · T043 — WHO IS EJECTED, read here because FR-036 is a money rule.
        | «إخراج» must not become an indirect deduction button, and the student
        | must not be punished twice: removed from the room AND locked out of
        | what the room produced.
        */
        $removedIds = DB::table('attendances')
            ->where('class_session_id', $session->getKey())
            ->whereNotNull('removed_at')
            ->pluck('student_user_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        /** @var array<int, User> $students */
        $students = [];

        foreach ($seatHolders as $seatHolder) {
            $students[(int) $seatHolder->getKey()] = $seatHolder;
        }

        $entries = [];

        foreach ($studentIds as $studentId) {
            $entry = $this->chargeOne(
                $session,
                $studentId,
                $type,
                isset($heldOn[$studentId]) ? (int) $heldOn[$studentId] : null,
                $workspace,
                $billableSeats,
                count($seatHolders),
                $mismatch,
                $covered[$studentId] ?? null,
                // Null means «not judged» — the pre-035 fallback, which charges.
                $chargedSeatIds === null
                    || in_array($studentId, $chargedSeatIds, true),
            );

            if ($entry !== null) {
                $entries[] = $entry;
            }

            $chargeable = $chargedSeatIds === null
                || in_array($studentId, $chargedSeatIds, true);

            if (! $chargeable && isset($students[$studentId])) {
                $this->openFreely(
                    $session,
                    $students[$studentId],
                    match (true) {
                        in_array($studentId, $removedIds, true) => SessionUnlock::REASON_REMOVED_FROM_ROOM,
                        ($covered[$studentId] ?? null) !== null => SessionUnlock::REASON_SUBSCRIPTION,
                        default => null,
                    },
                );
            }
        }

        // Re-read rather than re-stamped: `stamp()` writes `is_withheld` onto the
        // instance it is given, so re-stamping the same collection would
        // overwrite the very answers being compared against and every transition
        // would read as "no change".
        if ($entries !== []) {
            $this->announcer->announceStandingChanges(
                new EloquentCollection($this->accounts->creditsForMany($studentIds, (int) $course->getKey())
                    ->flatMap(fn (CourseCredits $credits) => $credits->rows)->all()),
                $wasBlocked,
            );
        }

        /*
        | ٠٣٥ — ⛔ AND THE FREEZE ENDS HERE, WITH THE VERDICT THAT ENDED IT.
        |
        | This is where a hold stops being a hold: the charged seats spent their
        | credit through the ledger a few lines above, and the exempt ones — an
        | excused absence, an ejection, a subscription, a session nobody judged —
        | get theirs back. Left out, `held_credits` never comes down for anybody
        | who ever attended: their available balance falls by one per lesson for
        | the life of the account, until a student who owns ten credits can book
        | nothing and no screen in the product can say why. It is what the fourth
        | nightly invariant would report the following night, by which time a
        | week of traffic sits between the cause and the alert.
        |
        | ⚠️ TWO BULK CALLS, NOT ONE PER SEAT, and each is two statements
        | whatever the room size — the shape the contract was written in. And
        | they are ABSOLUTE and claimed (`WHERE settled_at IS NULL`), so the
        | sweep re-charging a session that threw mid-loop settles nothing twice.
        |
        | ⚠️ AND THEY RUN BEFORE `stamp()`, for the same reason the stamp is last:
        | a throw here leaves the session unstamped, `ChargeUnbilledDeliveriesJob`
        | picks it up again, and the entries already written are refused by their
        | idempotency key while the holds are settled on the second pass.
        */
        $this->settleHolds($session, $studentIds, $chargedSeatIds);

        // AFTER the whole loop, never per seat. A throw partway through leaves
        // the stamp unwritten, the sweep picks the session up again, and the
        // seats already charged are refused by their idempotency key rather than
        // charged twice. Stamping per seat would mark a half-charged session
        // done, which is the silent loss this column exists to prevent.
        $this->stamp($session);

        return $entries;
    }

    /**
     * End every freeze on this session, charged or released.
     *
     * @param  list<int>  $seatIds
     * @param  array<int, int>|null  $chargedSeatIds  null means «not judged» —
     *                                                the pre-035 fallback,
     *                                                which charges every seat
     */
    private function settleHolds(ClassSession $session, array $seatIds, ?array $chargedSeatIds): void
    {
        $charged = $chargedSeatIds === null
            ? $seatIds
            : array_values(array_intersect($seatIds, $chargedSeatIds));

        $released = array_values(array_diff($seatIds, $charged));

        if ($charged !== []) {
            $this->settle->handle((int) $session->getKey(), CreditHold::OUTCOME_CHARGED, $charged);
        }

        if ($released !== []) {
            $this->settle->handle((int) $session->getKey(), CreditHold::OUTCOME_RELEASED, $released);
        }
    }

    /**
     * Who held a seat when it froze.
     *
     * `CancelledLate` counts: cancelling after the deadline does not release the
     * seat, so it was taught to. The same filter builds 005's register and 014's
     * teaching units — three readers of one rule, which is what keeps the
     * student's charge, the teacher's pay and the register in step.
     *
     * @return list<User>
     */
    private function seatHolders(ClassSession $session): array
    {
        $ids = $session->bookings()
            ->whereIn('status', [BookingStatus::Booked, BookingStatus::CancelledLate])
            ->pluck('student_user_id')
            ->unique()
            ->all();

        return array_values(User::query()->whereIn('id', $ids)->get()->all());
    }

    /**
     * The row this seat is charged to, read under the lock (spec 044).
     *
     * Null when the seat already has its entry on ANY of the student's rows. The
     * ledger's key is per row, so it does not answer this — not even for a student
     * with one row: a first run spends their last credit there, and a re-run would
     * open a typed row and charge the same seat again.
     */
    private function rowToCharge(ClassSession $session, CourseCredits $credits, CreditSessionType $type, ?int $heldOn): ?CreditBalance
    {
        if (CreditTransaction::query()
            ->withoutWorkspaceScope()
            ->whereIn('credit_balance_id', $credits->rows->modelKeys())
            ->where('type', CreditTransactionType::Consume)
            ->where('source_type', 'class_session')
            ->where('source_id', $session->getKey())
            ->exists()) {
            return null;
        }

        /** @var CreditBalance $first */
        $first = $credits->rows->first();

        return $credits->rows->firstWhere('id', $heldOn)
            ?? $credits->rowWithCredit($type)
            // Nothing to pay with: a debt of the lesson's own type.
            ?? $credits->row($type)
            ?? $this->accounts->balanceFor($first->student()->firstOrFail(), $first->course()->withoutWorkspaceScope()->firstOrFail(), $type);
    }

    private function chargeOne(
        ClassSession $session,
        int $studentId,
        CreditSessionType $type,
        ?int $heldOn,
        ?Workspace $workspace,
        int $billableSeats,
        int $seatHolders,
        bool $mismatch,
        ?Subscription $subscription = null,
        bool $chargeable = true,
    ): ?CreditTransaction {

        // The lock and the choice are one step: chosen outside, a second worker
        // could settle the freeze in between and send this one to another row.
        [$balance, $entry] = DB::transaction(function () use ($session, $studentId, $type, $heldOn, $workspace, $billableSeats, $seatHolders, $mismatch, $subscription, $chargeable): array {
            $credits = $this->accounts->creditsFor($studentId, (int) $session->course_id, lock: true);
            $balance = $this->rowToCharge($session, $credits, $type, $heldOn);

            if ($balance === null) {
                return [null, null];
            }

            if ($workspace !== null) {
                $balance->setRelation('workspace', $workspace);
            }

            return [$balance, $this->ledger->post(new CreditMovement(
                balance: $balance,
                type: CreditTransactionType::Consume,
                /*
                | ⚠️ ZERO, NOT «no entry» — and 035 · T034 adds a second road to the
                | same zero. A subscription covers the seat, OR the student was
                | exempt: gave notice through a reschedule nobody answered, was
                | excused before the room closed, or was ejected from it.
                |
                | Either way the ROW is written. Skipping it would look identical on
                | every balance assertion and would break
                | `ReconcileCreditBalancesJob`'s «one consumption entry per seat of a
                | charged session» — nightly, for every exempt student, permanently,
                | with the ledger and the balances still agreeing perfectly.
                */
                credits: $subscription === null && $chargeable ? -1 : 0,
                sourceType: 'class_session',
                // The idempotency key. The unique index on
                // (balance, type, source_type, source_id) is what makes a replayed
                // event, a retried job and an operator running the sweep twice land
                // on one entry — not a count-then-insert, which is the race itself.
                sourceId: (int) $session->getKey(),
                // Written at INSERT, because the ledger is append-only:
                // CreditTransaction::booted() throws on `updating`, so a discrepancy
                // noticed after the row exists has nowhere to go. A log line alone
                // does not survive rotation, and "worth a human look" has to.
                meta: [
                    'billable_seats' => $billableSeats,
                    'seat_holders' => $seatHolders,
                    'seat_count_mismatch' => $mismatch,
                    // ⚠️ THE ENTRY SAYS WHY IT COST NOTHING. A zero-credit Consume
                    // with no explanation beside it is indistinguishable from a bug
                    // to whoever reads the ledger next, and this column is written
                    // at INSERT because the ledger is append-only — a reason worked
                    // out later has nowhere to go.
                    'subscription_uuid' => $subscription?->uuid,
                    'plan_uuid' => $subscription?->plan?->uuid,
                    // 035 — the other reason a row can cost nothing. Without it a
                    // zero entry with no subscription behind it is indistinguishable
                    // from a defect to whoever reads the ledger in a month.
                    'exempt_seat' => ! $chargeable,
                ],
                // Explicit, though it is also the DTO's default. The floor guards
                // BOOKING; this is the recording of a debt already incurred.
                // Refusing it would leave the platform owing the teacher — 014
                // earned them their fee from this same event — with no claim
                // recorded against anyone (research › R17). Exam mode makes that
                // systematic, since it forces the floor to zero.
                enforceFloor: false,
            ))];
        });

        if ($entry === null || $balance === null) {
            // Already charged. The duplicate is the mechanism working rather
            // than a failure, so nothing is said and nothing is dispatched.
            return null;
        }

        // Dispatched HERE, not in the ledger: the ledger moves the balance inside
        // a transaction, and an event fired inside one announces a movement that
        // may still roll back.
        CreditConsumed::dispatch($entry, (int) $session->getKey());

        // The movement's own half only. The withholding flip is announced for the
        // whole room after the loop, because its four inputs are facts about the
        // workspace and the moment rather than about this student.
        //
        // ⚠️ NOT ANNOUNCED FOR A COVERED SEAT. Nothing moved, so a threshold
        // announcement here would tell a subscriber their balance had crossed a
        // line it is sitting exactly where it was — and «رصيدك يقترب من النفاد»
        // is the wrong sentence to send somebody who has paid for a month.
        if ($subscription === null && $chargeable) {
            $this->announcer->announceMovement($balance, -1);
        }

        return $entry;
    }

    /**
     * ٠٣٥ · T043 — a lock with no exit is not a lock, it is a wall.
     *
     * ⛔ TWO REASONS, NOT THREE, AND THE THIRD IS DELIBERATELY ABSENT. The task
     * names `charged_absence` beside these two; it is redundant BY CONSTRUCTION
     * and writing it would be a second answer to a question already answered.
     * Charged ⇒ `credit_verdict_at` stamped ⇒ `openableSessionIds()`'s second
     * query already opens the hour. A `session_unlocks` row for the same person
     * would be a row that can silently disagree with the column beside it.
     *
     * The two that are real are the two with NO WAY OUT:
     *
     *  · a SUBSCRIBER who was exempt has no credit balance to spend at all, so
     *    the offer prices an hour they cannot buy however long they look at it;
     *  · an EJECTED student is exempt because of the teacher's own decision, and
     *    charging them for the way back in would make «إخراج» a deduction button
     *    (FR-036 · FR-004).
     *
     * ⚠️ AND `reason` IS NOT DECORATION. A zero-credit unlock with nothing saying
     * why is indistinguishable from a defect a month later, which is the same
     * argument the zero-credit ledger entry's `exempt_seat` already carries.
     */
    private function openFreely(ClassSession $session, User $student, ?string $reason): void
    {
        if ($reason === null) {
            return;
        }

        try {
            $this->unlock->handle($student, $session, $reason, credits: 0);
        } catch (DomainException) {
            /*
            | Already open, or a session with no course. Both are the guard
            | working: this Action is reached by a replayed event and by the
            | sweep as well as by the close, so a second pass must be a no-op
            | rather than a second row — the `unique(student, session)` key is
            | the mechanism and this is where it reports.
            */
        }
    }

    private function stamp(ClassSession $session): void
    {
        if ($session->charged_at !== null) {
            return;
        }

        $session->forceFill(['charged_at' => now()])->save();
    }
}
