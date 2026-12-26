<?php

declare(strict_types=1);

namespace App\Modules\Settlement\Actions;

use App\Modules\LiveSessions\Enums\BookingStatus;
use App\Modules\LiveSessions\Models\Attendance;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\Settlement\Enums\SettlementBasis;
use App\Modules\Settlement\Enums\TeachingUnitStatus;
use App\Modules\Settlement\Models\SettlementRate;
use App\Modules\Settlement\Models\TeachingUnit;
use App\Modules\Settlement\Support\PackageCompletion;
use App\Modules\Settlement\Support\RateResolver;
use App\Modules\Settlement\Support\SettlementSettings;
use App\Shared\Actions\Action;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * One unit per frozen seat, for a session the teacher actually delivered.
 *
 * Reached only from `SessionDelivered`, which 005 fires solely when the teacher
 * joined, stayed long enough and the session ended normally. That condition is
 * NOT re-checked here: it lives in one file upstream on purpose, and a second
 * copy of it would be a second thing to keep in step.
 *
 * The seat count is the event's `billableSeats` — a fact about the moment the
 * cancellation window shut. The bookings are read for identity only, because a
 * row has to name whose seat it was; if the two disagree, that is a discrepancy
 * worth a human look rather than a number to quietly prefer (FR-007أ).
 */
class AccrueTeachingUnits extends Action
{
    public function __construct(
        private readonly RateResolver $rates,
        private readonly PackageCompletion $package,
        private readonly SettlementSettings $settings,
    ) {}

    /**
     * @param  list<int>  $subscriptionSeats  seat holders a duration package already paid for
     * @return list<TeachingUnit>
     */
    public function handle(
        ClassSession $session,
        int $billableSeats,
        array $subscriptionSeats = [],
        ?int $chargedSeats = null,
    ): array {
        $seatHolderIds = $this->seatHolderIds($session);

        if ($seatHolderIds === []) {
            return $this->compensateEmptySession($session, $billableSeats);
        }

        /*
        | ⚠️ ZERO FROZEN SEATS WITH SEAT HOLDERS PRESENT IS A MISSING FACT, NOT AN
        | EMPTY ROOM — the rule `Payments\Actions\ChargeSessionSeats` already
        | follows, repeated here rather than imported because `ContextIsolationTest`
        | forbids the import. Keep the two in step.
        |
        | `billable_seats` freezes at the cancellation deadline, and `BookSeat` does
        | not refuse a booking after it — so a room empty at the deadline and
        | booked an hour later freezes at zero. This branch used to send that
        | session to `compensateEmptySession()`: the students were CHARGED for the
        | hour (billing counts the seat holders) while the teacher was paid, at
        | most, a fraction of one seat for «an empty room» that was not empty.
        | The seat holders are the fact; the frozen count is an optimisation of it.
        */
        if ($billableSeats === 0) {
            // Logged like its twin, and NOT flagged for review: the gap is the
            // booking rule's, not anything the teacher did, and `needs_review`
            // is a question about the teacher's hour.
            Log::warning('settlement: accruing a delivered session whose frozen seat count is missing', [
                'class_session_id' => $session->getKey(),
                'seat_holders' => count($seatHolderIds),
            ]);

            $billableSeats = count($seatHolderIds);
        }

        $rate = $this->rateFor($session);

        /*
        | ⚠️ A SUBSCRIBER IS PAID FOR BY WHO TURNED UP, NOT BY WHO WAS BOOKED
        | (product decision 2026-09-05). Automatic booking puts every member of
        | the group into every lesson, so pricing a subscriber's seat by the
        | BOOKING pays the teacher for twelve people who were never in the room:
        | the seat count stopped being evidence of anything the moment nobody had
        | to press «احجز» for it to exist.
        |
        | ⚠️ AND IT IS ASKED FOR SUBSCRIBERS ONLY. Everywhere else in this product
        | attendance has NO financial effect — the billable count is frozen at the
        | cancellation deadline and never recomputed, and
        | `AttendanceHasNoFinancialEffectTest` fails the build over a breach. A
        | student who bought a LESSON bought the seat and pays for it whether they
        | come or not; a subscriber bought a MONTH, and the month has already paid.
        |
        | ⚠️ ONE OTHER READER, BY OWNER DECISION (2026-09-27): `compensateEmptySession()`
        | asks the same measured join to tell «booked and did not attend» from «an
        | open slot nobody took». It moves nothing on the STUDENT's side, and it is
        | reached only when no seat is charged at all.
        */
        $attended = $subscriptionSeats === [] ? [] : $this->attendedStudentIds($session);

        /*
        | ٠٣٥ · T070 · FR-014 — WHO THE TEACHER IS PAID FOR.
        |
        | The frozen per-seat verdict, read from the column that carries it:
        | `attendances.credit_verdict_at` stamped means THIS SEAT WAS CHARGED —
        | the attender, the silent no-show and the late canceller — and null
        | means exempt. One column, two readers, no second derivation: Payments
        | charges from it and Settlement pays from it, so the two halves of one
        | hour cannot drift apart.
        |
        | ⛔ AND `$chargedSeats === null` IS «NOT JUDGED», WHICH MEANS THE PRE-035
        | RULE VERBATIM — every seat holder earns. A session delivered before this
        | shipment, or inside the deploy window in which the code is up and the
        | migration is not, has no verdict to read; treating an absent column as
        | «nobody was charged» would pay every teacher on the platform nothing for
        | every lesson they had already taught.
        */
        $charged = $chargedSeats === null ? null : $this->chargedStudentIds($session);

        $missing = $this->package->missingReason($session);
        $mismatch = count($seatHolderIds) !== $billableSeats;

        /*
        | ٠٣٥ · T072 — WHAT «SUSPICIOUS» MEANS NOW.
        |
        | ZERO ATTENDEES BECAME AN ORDINARY STATE. A one-to-one hour the student
        | silently missed is delivered, charged and paid in full (FR-008), so
        | flagging it would put every such lesson in front of a human for ever —
        | and a review queue that is mostly ordinary is a queue nobody reads.
        |
        | ⛔ ZERO CHARGED SEATS ON A DELIVERED HOUR IS STILL A DEFECT SIGNAL, and
        | telling the two apart is the whole use of the pair of columns. Seats were
        | held, the teacher taught, and not one of them pays: every holder excused,
        | ejected or waiting on an unanswered reschedule. That is either a genuine
        | run of bad luck or a way around the platform, and both want a look.
        |
        | ⚠️ AND `$charged === null` IS NOT ZERO. It is the pre-035 era — nothing
        | was judged — where every seat earns and nothing is suspicious.
        */
        // Seat holders are known to be non-empty here: the early return above
        // sent the empty case to `compensateEmptySession()` before any of this ran.
        $noneCharged = $charged !== null && $charged === [];

        $earnedLately = $this->subscriberSeatsEarnedLately($session, $subscriptionSeats);

        /*
        | ⚠️ THE FLAG WAS FIRING FOR THE WRONG REASON, on every exempt seat.
        |
        | It read `$rateId === null`, and `$rateId` is null for a seat that simply
        | did not earn — so the excused student, the ejected one and the one whose
        | reschedule nobody answered each raised «no rate approved» against a
        | teacher whose rate was approved. The fact the flag is about is whether a
        | rate EXISTS, which is a question about the session and not about a seat.
        */
        $unpriced = $rate === null;
        $units = [];

        foreach ($seatHolderIds as $studentUserId) {
            /*
            | ⚠️ THE DECISION IS PER SEAT HOLDER, NOT PER SESSION (027 · FR-048).
            | One rate is resolved for the whole lesson, but a room mixes people
            | who bought a lesson with people who bought a month, and the second
            | kind must not make the payout grow with the timetable. A count on
            | the event could not do this — it would not say WHICH rows.
            |
            | The list arrives ON the delivery event. Settlement never asks the
            | money module about a subscription: `ContextIsolationTest` fails the
            | build on the first import in that direction, and this Action holds
            | no idea what a subscription is beyond «a seat already paid for».
            */
            $bySubscription = in_array($studentUserId, $subscriptionSeats, true);

            /*
            | ⚠️ THE SUBSCRIBER IS STILL JUDGED BY ATTENDANCE AND NOT BY THE
            | CHARGE, and the two really do differ for exactly this person. A
            | subscriber's month has already paid, so their seat is «chargeable»
            | in the register whether or not they appeared — reading the charge
            | here would pay the teacher for twelve people who were never in the
            | room, which is the product decision of 2026-09-05 inverted.
            |
            | Everybody else earns when their seat was CHARGED: the silent
            | no-show costs the teacher the whole hour and pays for it, and the
            | student who gave notice pays nothing and earns the teacher nothing.
            */
            $earns = match (true) {
                $bySubscription => in_array($studentUserId, $attended, true),
                $charged === null => true,
                default => in_array($studentUserId, $charged, true),
            };

            $unit = $this->accrueOne(
                $session,
                $studentUserId,
                $billableSeats,
                $earns ? $rate?->getKey() : null,
                $earns ? $rate?->amount_minor : 0,
                $missing,
                $mismatch,
                ($unpriced && ! $bySubscription) || $noneCharged,
                $bySubscription,
                $bySubscription && $earns && ($rate->amount_minor ?? 0) > 0
                    ? $this->holdReason($session, $earnedLately[$studentUserId] ?? 0)
                    : null,
            );

            if ($unit !== null) {
                $units[] = $unit;
            }
        }

        return $units;
    }

    /**
     * Why a subscriber's seat waits for an officer, or null when it does not.
     *
     * The month was paid once and the timetable is the teacher's to write, so
     * twelve five-minute lessons would otherwise earn twelve full rates.
     */
    private function holdReason(ClassSession $session, int $earnedLately): ?string
    {
        $minutes = $this->settings->subscriberMinMinutes();
        $limit = $this->settings->subscriberSessionsPer30Days();

        return match (true) {
            $session->duration_minutes < $minutes => 'الحصة أقصر من '.$minutes.' دقيقة، والأجر بانتظار مراجعة الإدارة.',
            $earnedLately >= $limit => 'تجاوز الطالب '.$limit.' حصة خلال 30 يوماً، والأجر بانتظار مراجعة الإدارة.',
            default => null,
        };
    }

    /**
     * Seats each subscriber already earned this teacher in the last thirty days.
     *
     * ponytail: a count, not a claim — two lessons of one teacher closing in the
     * same instant may both read 19. The calendar refuses overlapping lessons,
     * and the cost is one unit that skipped a review.
     *
     * @param  array<int, int>  $studentIds
     * @return array<int, int>
     */
    private function subscriberSeatsEarnedLately(ClassSession $session, array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }

        $at = $session->delivered_at ?? now();

        return TeachingUnit::query()
            ->withoutWorkspaceScope()
            ->where('teacher_profile_id', $session->teacher_profile_id)
            ->whereIn('student_user_id', $studentIds)
            ->where('basis', SettlementBasis::SubscriptionSeat->value)
            ->where('reversal_of_id', TeachingUnit::NOT_A_REVERSAL)
            // A held seat has not earned; counting it would hold the next one too.
            ->where('status', '!=', TeachingUnitStatus::Disputed->value)
            ->where('amount_minor', '>', 0)
            ->where('class_session_id', '!=', $session->getKey())
            ->where('delivered_at', '>', $at->copy()->subDays(30))
            ->groupBy('student_user_id')
            ->selectRaw('student_user_id, COUNT(*) as earned')
            ->pluck('earned', 'student_user_id')
            ->map(static fn (mixed $count): int => (int) $count)
            ->all();
    }

    /**
     * Who was actually in the room (027 · product decision 2026-09-05).
     *
     * `Present` and `Late` only. `Absent` is nobody taught, and `Excused` is an
     * absence the teacher decided not to hold against the STUDENT — a mercy
     * towards them, not an hour anybody spent in the lesson. The host's own row
     * is excluded: `CloseClassSession` judges delivery from it, and counting it
     * here would pay the teacher for attending themselves.
     *
     * ⚠️ AND THE SOURCE IS AN ALLOWLIST, NOT A DENYLIST. Only a mark meaning «was
     * in the room» earns: the heartbeat's own, and a teacher's manual correction
     * of it. That shape is deliberate and load-bearing for what is coming — a
     * student who missed the lesson and later watched the recording, or took the
     * handout, is to be marked ATTENDED for their own record and must NOT be
     * counted among the sessions the platform pays the teacher for (product
     * decision 2026-09-05: the platform sometimes opens a lesson for a new
     * student, or gives one as a reward). Written as a denylist, the day that
     * mark is introduced it would silently start earning; written this way, a new
     * source earns nothing until somebody adds it here on purpose.
     *
     * ⚠️ AND NO ENUM VALUE IS ADDED HERE FOR IT. A case with readers and no writer
     * is a requirement everybody believes is implemented — this tree has paid for
     * that once already (`ClassSessionStatus::Interrupted`). The catch-up mark
     * arrives with the thing that writes it.
     *
     * @return list<int>
     */
    private function attendedStudentIds(ClassSession $session): array
    {
        /*
        | ٠٣٥ · T070 — MEASURED, NEVER MARKED.
        |
        | ⛔ THE OLD PREDICATE LET A TEACHER DECIDE THEIR OWN PAY. It read
        | `status IN (Present, Late)` with `Manual` in the source allowlist, so a
        | teacher typing «حاضر» on a subscriber's row after the lesson moved money
        | towards themselves — which FR-004 and T027 forbid in as many words, and
        | which is the whole reason `credit_verdict_at` is frozen from the stay
        | rather than from the mark.
        |
        | `first_joined_at` is written by `RecordPresencePing` alone — a heartbeat
        | against our own route, from inside the room — so it is a fact nobody can
        | type. It is also exactly the question the 2026-09-05 decision asks:
        | «who TURNED UP», not «who stayed long enough». The stay bar is the
        | STUDENT'S charge and is deliberately not reused here: a subscriber who
        | sat for twenty minutes of an hour was in the room and the teacher taught
        | them, while the same twenty minutes does not reach the bar that decides
        | what a paying student is charged. Two questions, two predicates.
        |
        | ⚠️ AND IT NEEDS NO ERA BRANCH. The column has been written since ٠٠٥, so
        | a session delivered before ٠٣٥ answers it exactly as one delivered
        | after.
        */
        $attended = Attendance::query()
            ->withoutWorkspaceScope()
            ->where('class_session_id', $session->getKey())
            ->excludingHost($session)
            ->whereNotNull('first_joined_at')
            ->pluck('student_user_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        return array_values($attended);
    }

    /**
     * Whose seat was CHARGED — the frozen verdict, per seat (٠٣٥ · FR-014).
     *
     * ⚠️ `excludingHost()` FOR THE REASON IT EXISTS: the teacher has an attendance
     * row on purpose (`CloseClassSession` judges delivery from it), so a query
     * without it would hand them an extra teaching unit for attending their own
     * lesson, in every session, for ever.
     *
     * @return list<int>
     */
    private function chargedStudentIds(ClassSession $session): array
    {
        return array_values(Attendance::query()
            ->withoutWorkspaceScope()
            ->where('class_session_id', $session->getKey())
            ->excludingHost($session)
            ->whereNotNull('credit_verdict_at')
            ->pluck('student_user_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all());
    }

    /**
     * Who held a seat when it froze.
     *
     * `CancelledLate` counts: cancelling after the deadline does not release the
     * seat, so the teacher taught to it. This is the same filter 005 uses to
     * build the register, which is what keeps the two in step.
     *
     * @return list<int>
     */
    private function seatHolderIds(ClassSession $session): array
    {
        return array_values(array_map(
            static fn ($id): int => (int) $id,
            $session->bookings()
                ->whereIn('status', [BookingStatus::Booked, BookingStatus::CancelledLate])
                ->pluck('student_user_id')
                ->all(),
        ));
    }

    /**
     * The teacher's own approved rate — or, for a lesson that changed hands with
     * its course, the previous teacher's when that one is LOWER (owner decision
     * 2026-12-26): the students may have paid at the old rate, so the platform
     * does not pay the difference. A teacher with no rate of their own never
     * borrows one; the unit is flagged for review as always.
     */
    private function rateFor(ClassSession $session): ?SettlementRate
    {
        $resolve = fn (int $profileId): ?SettlementRate => $this->rates->resolve(
            $profileId,
            $session->type,
            $session->starts_at,
            $session->subject_id === null ? null : (int) $session->subject_id,
            // Passed, not left to default. Omitting it left the fifth argument
            // null, which made `orWhere('grade_level', null)` the only branch
            // that could ever match — so every grade-specific rate a teacher had
            // approved was invisible at settlement and the general rate was paid
            // instead. Spec 006 resolves the SAME rate for the purchase price,
            // so the two sides would disagree from the first grade-scoped rate.
            $session->grade_level,
        );

        $own = $resolve((int) $session->teacher_profile_id);
        $previous = $own === null || $session->transferred_from_profile_id === null
            ? null
            : $resolve((int) $session->transferred_from_profile_id);

        return $previous !== null && $previous->amount_minor < $own->amount_minor ? $previous : $own;
    }

    private function accrueOne(
        ClassSession $session,
        int $studentUserId,
        int $billableSeats,
        ?int $rateId,
        ?int $amountMinor,
        ?string $missing,
        bool $mismatch,
        bool $needsReview,
        bool $bySubscription = false,
        ?string $hold = null,
    ): ?TeachingUnit {
        // A missing rate must not swallow the work: the hour was taught, and a
        // unit worth nothing that says so is recoverable, while no row at all is
        // a gap nobody notices until the teacher counts.
        //
        // ⚠️ THE REVIEW FLAG IS DECIDED BY THE CALLER, which is the only place
        // that can see the session-wide facts it is about — whether a rate exists
        // at all, and whether the hour charged nobody (T072). Derived here from
        // `$rateId`, it fired on every seat that merely did not earn.
        $attributes = [
            'workspace_id' => (int) $session->workspace_id,
            'student_user_id' => $studentUserId,
            'teacher_profile_id' => (int) $session->teacher_profile_id,
            'class_session_id' => (int) $session->getKey(),
            'session_type' => $session->type,
            'settlement_rate_id' => $rateId,
            'amount_minor' => $amountMinor ?? 0,
            'currency' => $this->settings->currency(),
            'frozen_seats' => $billableSeats,
            /*
            | ٠٣٥ · T071 — THE THREE NUMBERS, FROZEN TOGETHER (FR-014).
            |
            | Copied onto the row rather than joined back to the session, for the
            | reason `frozen_seats` is a column: a unit is a record of a moment
            | that has passed, and a statement that re-derived these would show a
            | different answer every time the register was edited afterwards.
            |
            | Read off the model, which is correct on BOTH paths and by
            | construction: `CloseClassSession::freezeSeatVerdict()` stamps the two
            | attributes from the row it just claimed, BEFORE dispatching — and
            | `SessionDelivered` serializes the attributes as they stand at that
            | moment. Null stays null: «not judged» is the pre-035 era and is not
            | zero, which would read as «nobody came and nobody paid».
            */
            'attended_seats' => $session->attended_seats,
            'charged_seats' => $session->charged_seats,
            'basis' => $bySubscription ? SettlementBasis::SubscriptionSeat : SettlementBasis::FrozenSeat,
            'status' => match (true) {
                $hold !== null => TeachingUnitStatus::Disputed,
                $missing !== null => TeachingUnitStatus::PendingPackage,
                default => TeachingUnitStatus::Accrued,
            },
            'pending_reason' => $hold ?? $missing,
            'recording_fault' => $missing === null && $this->package->isRecordingFault($session),
            'needs_review' => $needsReview || $mismatch || $hold !== null,
            'delivered_at' => $session->delivered_at ?? now(),
            'accrued_at' => $missing === null && $hold === null ? now() : null,
            'reversal_of_id' => TeachingUnit::NOT_A_REVERSAL,
        ];

        try {
            return TeachingUnit::query()->create($attributes);
        } catch (QueryException $e) {
            // The unique index on (session, student, reversal_of_id) is what
            // makes this idempotent — not a count-then-insert, which is the
            // definition of the race. A retried job, a replayed event and an
            // operator running the sweep twice all land here.
            if ($this->isDuplicate($e)) {
                return null;
            }

            throw $e;
        }
    }

    /**
     * A session with no seat holder — nobody booked it, or every booking was
     * cancelled in time or released. Only the second can ever be compensated.
     *
     * Earns nothing by default (FR-008هـ): zero seats is a suspicious state —
     * a mis-scheduled slot, a test, an attempt to route around the platform — and
     * paying for it silently is how that becomes a habit. The switch exists
     * because a teacher who showed up and delivered the package may still
     * deserve something, and either way the session is flagged (FR-008ح).
     *
     * @return list<TeachingUnit>
     */
    private function compensateEmptySession(ClassSession $session, int $billableSeats): array
    {
        if (! $this->settings->zeroAttendanceCompensationEnabled()) {
            return [];
        }

        /*
        | ⛔ ONLY A SESSION SOMEBODY BOOKED AND DID NOT ATTEND (owner decision
        | 2026-09-27). An open slot nobody ever booked earns nothing, with the
        | switch on or off: paying for it is paying a teacher to publish empty
        | hours, which is the habit FR-008هـ exists to stop.
        |
        | ⚠️ AND WHAT CAN ACTUALLY REACH THIS LINE IS NARROWER THAN IT SOUNDS. A
        | student who booked and did not come still holds their seat (`Booked`),
        | so that session takes the normal path above and is paid IN FULL. The
        | bookings left here are the ones that no longer hold a seat — cancelled
        | in time or released — so «booked and did not attend» means one of those,
        | for a student with no measured join (`first_joined_at`).
        |
        | Enforced here, in the Action, and not in the setting's help text: the
        | seeders, the listener and the repair paths all come through this door.
        */
        $attended = $this->attendedStudentIds($session);

        $bookedAndAbsent = $session->bookings()
            ->when($attended !== [], fn ($query) => $query->whereNotIn('student_user_id', $attended))
            ->exists();

        if (! $bookedAndAbsent) {
            return [];
        }

        $rate = $this->rateFor($session);

        if ($rate === null) {
            return [];
        }

        $amount = intdiv($rate->amount_minor * $this->settings->zeroAttendanceCompensationPercent(), 100);

        if ($amount === 0) {
            return [];
        }

        $attributes = [
            'workspace_id' => (int) $session->workspace_id,
            // No seat means no student. The column is nullable in intent but not
            // in schema, so the teacher's own user id stands in as the subject of
            // a row that is about them, not about a learner.
            'student_user_id' => (int) $session->teacherProfile?->user_id,
            'teacher_profile_id' => (int) $session->teacher_profile_id,
            'class_session_id' => (int) $session->getKey(),
            'session_type' => $session->type,
            'settlement_rate_id' => $rate->getKey(),
            'amount_minor' => $amount,
            'currency' => $this->settings->currency(),
            'frozen_seats' => $billableSeats,
            'attended_seats' => $session->attended_seats,
            'charged_seats' => $session->charged_seats,
            'basis' => SettlementBasis::ZeroAttendanceCompensation,
            'status' => TeachingUnitStatus::Accrued,
            'needs_review' => true,
            'delivered_at' => $session->delivered_at ?? now(),
            'accrued_at' => now(),
            'reversal_of_id' => TeachingUnit::NOT_A_REVERSAL,
        ];

        /*
         * ⚠️ THE SAME GUARD ITS SIBLING HAS, AND ITS ABSENCE HERE WAS LOAD-BEARING.
         *
         * `accrueOne()` wraps its `create()` because the unique index on
         * (session, student, reversal_of_id) is what makes accrual idempotent —
         * and this row lands on that same index, with the TEACHER standing in as
         * the student. So a redelivered event, a retried job or an operator
         * running the sweep twice threw a `QueryException` out of the listener
         * rather than returning quietly.
         *
         * That mattered far past this method: until this listener was queued, the
         * throw propagated into `CloseClassSession` and took the guardian report,
         * the counters and the recording ingest with it. Both halves are fixed;
         * either alone would have left the other's failure mode intact.
         */
        try {
            $unit = TeachingUnit::query()->create($attributes);
        } catch (QueryException $e) {
            if ($this->isDuplicate($e)) {
                return [];
            }

            throw $e;
        }

        return [$unit];
    }

    private function isDuplicate(QueryException $e): bool
    {
        $message = strtolower($e->getMessage());

        return str_contains($message, 'unique') || str_contains($message, 'duplicate');
    }
}
