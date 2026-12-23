<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Data\CreditMovement;
use App\Modules\Payments\Enums\BillingMode;
use App\Modules\Payments\Enums\ConsentDocument;
use App\Modules\Payments\Enums\CreditSessionType;
use App\Modules\Payments\Enums\CreditTransactionType;
use App\Modules\Payments\Enums\ZeroBalanceBehavior;
use App\Modules\Payments\Exceptions\InsufficientCreditsException;
use App\Modules\Payments\Models\CreditBalance;
use App\Modules\Payments\Models\CreditLot;
use App\Modules\Payments\Models\CreditTransaction;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The ledger. Every credit that ever moves, moves through here.
 *
 * Two things live in this class and nowhere else:
 *
 *   1. THE PREDICATE (data-model §5أ). One definition of the floor, of what a
 *      balance can afford, and of what "withheld" means. A second copy is a copy
 *      that drifts, and the two would disagree about the default case first —
 *      `remaining = 0, limit = 0`, which is every student on their first day.
 *
 *   2. THE ORDER (data-model §5ب). Entry first, then lots, then the balance.
 *      Decrementing first means a redelivered event debits twice while the
 *      duplicate entry is ignored once, and the balance stops equalling the sum
 *      of its entries — permanently, and with nothing to notice it.
 *
 * Nothing here dispatches an event. The balance is moved inside a transaction,
 * and an event fired inside one announces a movement that may still roll back.
 * The Actions dispatch, after commit.
 */
class CreditLedger
{
    public function __construct(
        private readonly BillingSettings $settings,
        private readonly ConsentRegistry $consent,
    ) {}

    // ── The predicate ───────────────────────────────────────────────────────

    /**
     * How far below zero this balance may go, as a negative number or zero.
     *
     * Four ways to reach zero, and each is a different refusal wearing the same
     * number: a mode that defers nothing, an exam-mode window, a ceiling of zero
     * — and no CURRENT agreement to owe.
     *
     * ⚠️ THE CONSENT ARGUMENT DEFAULTS TO `false`, WHICH IS THE SAFE DIRECTION.
     * FR-048 permits no deferral without a recorded agreement, so a caller that
     * forgets to ask gets a floor of zero: the student is told to pay, which is
     * wrong and visible. The other default would let debt run silently on an
     * agreement nobody gave, which is wrong and invisible.
     *
     * ⚠️ AND IT IS ASKED PER READ, never stamped on the balance (FR-049). The
     * ceiling of a student who has not signed the newly published terms is not
     * zeroed — it is IGNORED, and starts meaning something again the moment they
     * sign. Zeroing the column instead would need a sweep on publish, a second
     * sweep to restore, and a stored number that disagrees with the rule between
     * them.
     */
    public function floorFor(
        CreditBalance $balance,
        BillingMode $mode,
        bool $insideExamWindow = false,
        bool $consentCurrent = false,
    ): int {
        if (! $mode->allowsDeferral() || $insideExamWindow || ! $consentCurrent) {
            return 0;
        }

        return -$balance->credit_limit_credits;
    }

    /**
     * The floor for this balance, reading the mode and the consent itself.
     *
     * The form every caller should use. {@see self::floorFor()} takes both as
     * arguments, which is right for a unit test and for a bulk reader and wrong
     * for a call site: a caller that fetches the mode itself is a second place the
     * mode is read, and FR-013 gives that job to BillingSettings alone.
     *
     * The exam window is passed in rather than looked up here, because the one
     * caller that charges a whole session's seats reads it once for the session
     * instead of once per student.
     *
     * The zero-ceiling short circuit is not an optimisation of the arithmetic —
     * it is what keeps the consent query off the path of the launch default. A
     * workspace in `PREPAID_CREDITS` has every ceiling at zero, so the floor is
     * zero whatever the answer would have been.
     */
    public function floorForBalance(CreditBalance $balance, bool $insideExamWindow = false): int
    {
        if ($balance->credit_limit_credits === 0) {
            return 0;
        }

        return $this->floorFor(
            $balance,
            $this->settings->mode($balance->workspace),
            $insideExamWindow,
            $this->consent->forStudentIds(
                [(int) $balance->student_user_id],
                ConsentDocument::DeferredPaymentTerms,
            ) !== [],
        );
    }

    public function canAfford(CreditBalance $balance, int $credits, int $floor): bool
    {
        return $balance->remaining_credits - $credits >= $floor;
    }

    /**
     * ٠٣٥ — «هل يكفي لالتزامٍ جديد؟», which subtracts what is already frozen.
     *
     * ⛔ A SECOND PREDICATE BESIDE `canAfford()`, NEVER A CHANGE TO IT. This is
     * asked at exactly two doors — placing a hold, and spending a credit to open
     * a session's content — and both are a NEW voluntary commitment, where a
     * credit already promised to a booked seat must not be spendable twice.
     *
     * ⚠️ `canAfford()` IS THE SINGLE SPELLING OF «CAN THIS STUDENT PAY», AND
     * `isBlocked()` CALLS IT. So subtracting the held credits there would mean:
     * a student with one credit books one session ⇒ available is zero ⇒ blocked
     * ⇒ refused entry to the room that booking bought, and refused every lesson
     * in a course they paid for. That is the exact harm the frozen credit exists
     * to prevent, produced by the guard meant to prevent it.
     *
     * ⚠️ AND «WITHHELD» IS DERIVED FROM THIS FAMILY IN THREE OTHER MODULES
     * (`BookingEligibility`, `IssuePlaybackGrant`, `SubscriptionEligibility`),
     * so the blast radius of widening `canAfford()` is the whole product.
     */
    public function canCommit(CreditBalance $balance, int $credits, int $floor): bool
    {
        return $balance->remaining_credits - $balance->held_credits - $credits >= $floor;
    }

    /**
     * Withheld — derived, never stored.
     *
     * "Cannot afford one more credit", which at `remaining = 0, limit = 0` is
     * TRUE. An earlier formulation answered "not withheld" in exactly that case,
     * which is the state a student is in before they have bought anything.
     *
     * FR-027 then splits that refusal in two, and the split is not cosmetic:
     *
     *   · `$floor < 0` — the student had real deferral room and has now used all
     *     of it. That is owing money, and the block is UNCONDITIONAL (US5/3).
     *   · `$floor === 0` — the balance simply ran out, with nothing deferred.
     *     This is the case FR-027 makes configurable: block, remind, or both.
     *
     * Gating the whole predicate on the switch instead would let a workspace set
     * to `remind` carry a student straight past their credit limit, which is the
     * one number the ceiling exists to be.
     *
     * ⚠️ `$floor < 0` WAS THE WHOLE TEST FOR "OWES MONEY", AND US6 BROKE IT. A
     * demoted student (FR-040) keeps their negative balance and has their ceiling
     * set to zero, so the floor stops reporting the debt that is still there — and
     * in a `remind` workspace they would carry on booking at −3, −4, for ever,
     * which is exactly the student the demotion was aimed at. The balance itself
     * is asked as well, and either answer blocks unconditionally.
     *
     * What survives of `remind` is the case it was written for: a balance that ran
     * out AT zero with nothing deferred.
     *
     * The `remind` HALF of the behaviour is not here and cannot be: a
     * notification with no seeded template is dropped silently, so it lands with
     * its NotificationType and template in US5.
     */
    public function isBlocked(CreditBalance $balance, int $floor, ZeroBalanceBehavior $behavior): bool
    {
        if ($this->canAfford($balance, 1, $floor)) {
            return false;
        }

        if ($floor < 0 || $balance->remaining_credits < 0) {
            return true;
        }

        return $behavior->blocks();
    }

    /**
     * The form every call site should use — the behaviour read from settings.
     *
     * Paired with {@see self::isBlocked()} for the same reason
     * {@see self::floorForBalance()} is paired with {@see self::floorFor()}: the
     * explicit-argument version is what makes the arithmetic testable without a
     * workspace behind it, and the resolving version is what keeps FR-013's "one
     * place reads the billing decision" true at the call sites.
     */
    /**
     * ٠٣٥ — does a ZERO balance stop this student booking in this workspace?
     *
     * ⚠️ ASKED BY THE HOLD, AND ONLY BY IT. A freeze is a guard on the
     * arithmetic, and in a workspace that collects cash by hand there is no
     * arithmetic to guard: every student sits at zero for ever and books
     * perfectly legitimately (`isBlocked()` falls through to the behaviour,
     * which does not block). Comparing against the floor there refuses a booking
     * the product allows — measured, thirteen existing cases.
     *
     * The behaviour is read through `BillingSettings` like every other billing
     * decision (FR-013): one place reads it, and this is not a second one.
     */
    public function blocksAtZeroFor(CreditBalance $balance): bool
    {
        return $this->settings->zeroBalanceBehavior($balance->workspace)->blocks();
    }

    public function isBlockedForBalance(CreditBalance $balance, int $floor): bool
    {
        return $this->isBlocked(
            $balance,
            $floor,
            $this->settings->zeroBalanceBehavior($balance->workspace),
        );
    }

    /**
     * How deep this balance has fallen, as a RANK in the workspace's thresholds.
     *
     * 0 is above every threshold; 1 is past the first; and so on. A rank rather
     * than a remembered number because thresholds are editable — storing "we
     * alerted at 3" and then editing 3 to 2 would either replay the alert or
     * swallow the next one, depending on which way the edit went.
     *
     * @param  list<int>  $thresholds  highest first, as BillingSettings returns them
     */
    public function tierFor(int $remaining, array $thresholds): int
    {
        $tier = 0;

        foreach ($thresholds as $threshold) {
            if ($remaining <= $threshold) {
                $tier++;
            }
        }

        return $tier;
    }

    /**
     * Move `notified_tier` to match where the balance now stands, and report a
     * crossing only when it went DOWN (FR-034).
     *
     * Two conditional UPDATEs, the seat idiom, inside the movement's own
     * transaction. That placement is what makes "the same alert never repeats"
     * true under concurrency: two workers charging the same balance both compute
     * the same tier, and exactly one of them affects a row.
     *
     * Both directions run for EVERY movement type, never only for consumption.
     * A purchase that lifts the balance back up has to reset the rank, or the
     * next fall to the same depth finds `notified_tier` already there and is
     * announced to nobody.
     */
    private function reconcileTier(CreditMovement $movement, CourseCredits $rows): ?int
    {
        $id = $movement->balance->getKey();

        // Read back inside the transaction, so it is our own write we are ranking.
        // And across the rows this one is spent beside: old credit reaching zero
        // is not «running low» while the new credit is full (spec 044).
        $remaining = $rows->ownedFor($rows->rows->first(
            fn (CreditBalance $row): bool => $row->is($movement->balance),
        )?->session_type);

        $tier = $this->tierFor($remaining, $this->settings->alertThresholds($movement->balance->workspace));

        $claimed = DB::table('credit_balances')
            ->where('id', $id)
            ->where('notified_tier', '<', $tier)
            ->update(['notified_tier' => $tier]);

        if ($claimed > 0) {
            return $tier;
        }

        // Rising. Reset so the next fall is heard, and announce nothing — nobody
        // needs telling that they are better off than they were.
        DB::table('credit_balances')
            ->where('id', $id)
            ->where('notified_tier', '>', $tier)
            ->update(['notified_tier' => $tier]);

        return null;
    }

    /**
     * Stamp or clear `negative_since` to match where the balance now stands.
     *
     * Two conditional UPDATEs keyed on the column's own state, inside the
     * movement's transaction — no read, so nothing can be decided from a value
     * that changed between the SELECT and the UPDATE. The stamp is set only when
     * it is null, which is what makes it the moment the balance FIRST went under
     * rather than the moment of the last charge; a plain `SET negative_since =
     * now()` on every negative movement would keep pushing the date forward and
     * the fourteen-day window would never elapse.
     *
     * Stored rather than derived because the sweep's alternative is scanning the
     * ledger of every balance on the platform to ask one question.
     */
    private function reconcileNegativeSince(CreditMovement $movement): void
    {
        $id = $movement->balance->getKey();

        DB::table('credit_balances')
            ->where('id', $id)
            ->where('remaining_credits', '<', 0)
            ->whereNull('negative_since')
            ->update(['negative_since' => now()]);

        DB::table('credit_balances')
            ->where('id', $id)
            ->where('remaining_credits', '>=', 0)
            ->whereNotNull('negative_since')
            ->update(['negative_since' => null]);
    }

    /** @return Collection<int, CreditBalance> every row this student holds in this course */
    private function courseRows(CreditBalance $balance, bool $lock = false): Collection
    {
        return CreditBalance::query()
            ->withoutWorkspaceScope()
            ->where('student_user_id', $balance->student_user_id)
            ->where('course_id', $balance->course_id)
            ->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get();
    }

    /**
     * Pay a debt on one of the student's rows from free credit on another (044).
     *
     * Typed credit pays the old untyped debt, and untyped credit pays a debt of
     * either type. The two types never pay for each other. Never more than the
     * debt, never more than what is free, so a debt is reduced and not moved.
     *
     * Called by every movement and by a released hold, under the rows' lock.
     *
     * @param  CourseCredits  $credits  the rows as they stand now
     */
    public function settleOwnDebts(CourseCredits $credits): void
    {
        $any = $credits->row(CreditSessionType::Any);

        if ($any === null || $credits->rows->count() < 2) {
            return;
        }

        foreach ([CreditSessionType::Individual, CreditSessionType::Group] as $type) {
            $typed = $credits->row($type);

            if ($typed !== null) {
                $this->payFrom($typed, $any);
                $this->payFrom($any, $typed);
            }
        }
    }

    private function payFrom(CreditBalance $payer, CreditBalance $debtor): void
    {
        $amount = min(-$debtor->remaining_credits, $payer->remaining_credits - $payer->held_credits);

        if ($amount < 1) {
            return;
        }

        // The debtor's own latest entry names this transfer: a debt is never
        // without one, and each transfer adds another, so the key cannot repeat.
        $cause = (int) CreditTransaction::query()
            ->withoutWorkspaceScope()
            ->where('credit_balance_id', $debtor->getKey())
            // Locked for the same reason the rows are: the CURRENT value.
            ->lockForUpdate()
            ->max('id');

        foreach ([[$payer, -$amount], [$debtor, $amount]] as [$row, $credits]) {
            $this->post(new CreditMovement(
                balance: $row,
                type: CreditTransactionType::Transfer,
                credits: $credits,
                sourceType: 'credit_transfer',
                sourceId: $cause,
            ));

            $row->remaining_credits += $credits;
        }
    }

    // ── The write ───────────────────────────────────────────────────────────

    /**
     * Record one movement. Returns null when it was a duplicate.
     *
     * One transaction per movement — never one per session. A transaction
     * spanning thirty seats makes one student's refusal roll back the other
     * twenty-nine, and holds thirty rows locked across the whole listener.
     *
     * @throws RuntimeException when the entry could not be written and no
     *                          matching entry exists — the insert failed for a
     *                          real reason (a null, a foreign key, a range) that
     *                          insertOrIgnore flattened into "zero rows"
     */
    public function post(CreditMovement $movement): ?CreditTransaction
    {
        return DB::transaction(function () use ($movement): ?CreditTransaction {
            $transfer = $movement->type === CreditTransactionType::Transfer;

            // First, and by id: the debt this movement may settle can sit on another
            // of the student's rows, so all of them are taken before any is written.
            // A transfer runs under the lock of the movement that caused it. Read
            // locked the second time too: a caller that already read something in its
            // own transaction would be handed the siblings as they were then.
            if (! $transfer) {
                $this->courseRows($movement->balance, lock: true);
            }

            $entry = $this->writeEntry($movement);

            if ($entry === null) {
                return null;
            }

            if ($movement->credits < 0 && $movement->drawsFromLots) {
                $this->drawFromLots($entry, -$movement->credits);
            }

            if (! $this->applyToBalance($movement)) {
                // The floor refused it. Undoing the entry we just wrote is the
                // one deletion this ledger performs, and it happens inside the
                // same transaction — so it is a rollback, not an amendment.
                throw new InsufficientCreditsException(
                    'الرصيد لا يكفي لإتمام هذه العملية.',
                );
            }

            // ⚠️ THE SIGN DECIDES, NEVER THE TYPE. Every credit that raises a
            // balance has to sit in a lot, or the drawer has nothing to take it
            // from and `lotsAgainstBalances()` reports the balance for ever — an
            // excuse accepted late (`Adjustment` +1) and a manual correction
            // upwards both did, nightly. See the docblock of `openLot()`.
            if ($movement->credits > 0) {
                $this->openLot($entry, $movement);
            }

            // Inside the transaction, and stamped on the caller's own instance
            // rather than dispatched. The instance is how the Action learns what
            // to announce AFTER commit, which is the same reason nothing else
            // here dispatches — precedent: WithholdingReader::stamp().
            $rows = $transfer ? null : new CourseCredits($this->courseRows($movement->balance, lock: true));

            if ($rows !== null) {
                $movement->balance->setAttribute('crossed_tier', $this->reconcileTier($movement, $rows));
            }

            $this->reconcileNegativeSince($movement);

            if ($rows !== null) {
                $this->settleOwnDebts($rows);
            }

            return $entry;
        });
    }

    /**
     * Step 1 and 2 of the order: insertOrIgnore, then read back on zero rows.
     *
     * `uuid` and `created_at` are in the array EXPLICITLY. insertOrIgnore is a
     * Query Builder call, so no model is instantiated and `creating` never fires
     * — HasUuid does not run. On MySQL the resulting NOT NULL violation is
     * downgraded to a warning and `''` is stored, after which every later entry
     * in the entire product collides with that row on `unique(uuid)`, is read as
     * "already recorded", and is silently skipped.
     */
    private function writeEntry(CreditMovement $movement): ?CreditTransaction
    {
        $uuid = (string) Str::uuid();

        $inserted = CreditTransaction::query()->insertOrIgnore([
            'uuid' => $uuid,
            'credit_balance_id' => $movement->balance->getKey(),
            'workspace_id' => $movement->balance->workspace_id,
            'type' => $movement->type->value,
            'credits' => $movement->credits,
            'source_type' => $movement->sourceType,
            'source_id' => $movement->sourceId,
            'performed_by' => $movement->performedBy,
            'reason' => $movement->reason,
            'meta' => $movement->meta === null ? null : json_encode($movement->meta, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);

        if ($inserted > 0) {
            return CreditTransaction::query()->withoutWorkspaceScope()->where('uuid', $uuid)->firstOrFail();
        }

        $existing = $this->findByIdempotencyKey($movement);

        if ($existing !== null) {
            return null;
        }

        throw new RuntimeException(
            'Credit entry was not written and no matching entry exists — insertOrIgnore swallowed a real failure.',
        );
    }

    private function findByIdempotencyKey(CreditMovement $movement): ?CreditTransaction
    {
        $query = CreditTransaction::query()
            ->withoutWorkspaceScope()
            ->where('credit_balance_id', $movement->balance->getKey())
            ->where('type', $movement->type->value)
            ->where('source_type', $movement->sourceType);

        // Null is distinct from null in a unique index on both MySQL and SQLite,
        // so a null source_id never deduplicates anything. The Action mints one
        // from the caller's idempotency key rather than relying on the database.
        $query = $movement->sourceId === null
            ? $query->whereNull('source_id')
            : $query->where('source_id', $movement->sourceId);

        return $query->first();
    }

    /**
     * Step 3: the atomic move. One conditional UPDATE, never a read then a write.
     *
     * `credit_limit_credits` appears as a COLUMN in the condition, never as a
     * bound value: binding it would mean a limit changed concurrently is invisible
     * to the charge, which is the read-then-write this statement exists to remove.
     *
     * ⚠️ CAST(... AS SIGNED) is mandatory and the algebra must not be rearranged.
     * In MySQL one unsigned operand makes the whole result unsigned, so the
     * tempting `remaining + limit >= n` throws ERROR 1690 at `remaining = −3` —
     * a 500 on exactly the students the guard exists to protect, in production
     * only, because SQLite shows nothing.
     *
     * Written as two branches rather than the GREATEST() of the design note:
     * SQLite has no GREATEST, and a statement that only runs on one of the two
     * engines is a statement the test suite cannot exercise.
     */
    private function applyToBalance(CreditMovement $movement): bool
    {
        $query = DB::table('credit_balances')->where('id', $movement->balance->getKey());

        if ($movement->enforceFloor && $movement->credits < 0) {
            /*
            | ٠٣٥ — الفرعُ الثالثُ والرابع: الأرضيّةُ نفسُها، مطروحاً منها المحجوز.
            |
            | ⚠️ READ HERE AND NOWHERE ELSE. `subtractHeld` is true for exactly
            | one movement — the student spending a credit to open a session
            | they did not sit in — and putting it anywhere near `canAfford()`
            | would lock a student with one credit and one booking out of their
            | own room. See the flag's own docblock.
            |
            | ⚠️ AND `CAST(... AS SIGNED)` ON `held_credits` TOO. One unsigned
            | operand makes the whole expression unsigned in MySQL, so
            | `remaining - held + delta` at a zero balance raises ERROR 1690 —
            | on the first press of the button by any student with an empty
            | balance, in production only, because SQLite has no unsigned
            | arithmetic to overflow. `held_credits` is a SIGNED column for the
            | same reason its three neighbours are.
            */
            $query = match (true) {
                $movement->subtractHeld && $movement->zeroFloor => $query->whereRaw(
                    'CAST(remaining_credits AS SIGNED) - CAST(held_credits AS SIGNED) + ? >= 0',
                    [$movement->credits],
                ),
                $movement->subtractHeld => $query->whereRaw(
                    'CAST(remaining_credits AS SIGNED) - CAST(held_credits AS SIGNED) + ? >= -1 * CAST(credit_limit_credits AS SIGNED)',
                    [$movement->credits],
                ),
                $movement->zeroFloor => $query->whereRaw('remaining_credits + ? >= 0', [$movement->credits]),
                default => $query->whereRaw(
                    'remaining_credits + ? >= -1 * CAST(credit_limit_credits AS SIGNED)',
                    [$movement->credits],
                ),
            };
        }

        $delta = $movement->credits;

        // Consumption is the only movement that touches `consumed`. Everything
        // else — a purchase, a bonus, a refund, an expiry, a correction — moves
        // `purchased`, so that remaining = purchased − consumed holds after every
        // one of them. A refund that raised `consumed` would show a student
        // sessions they never took.
        $deltas = ['remaining_credits' => $delta];

        if ($movement->type === CreditTransactionType::Consume) {
            $deltas['consumed_credits'] = -$delta;
        } else {
            $deltas['purchased_credits'] = $delta;
        }

        // incrementEach, not update(): every counter moves RELATIVE to the value
        // in the row, so no value read a moment ago is written back over a
        // concurrent one.
        $applied = $query->incrementEach($deltas, [
            'last_transaction_at' => now(),
            // The dormancy notice is about a balance nobody has touched, so any
            // movement ends the dormancy it was sent about. Cleared here rather
            // than in the sweep: this is the moment it stopped being true, and a
            // sweep that cleared it would only notice the next night.
            //
            // "Any movement" includes an EXPIRY, which resets a dormant balance's
            // clock without its owner doing anything. Deliberate and harmless
            // here: expiry is switched off at launch, and a lot running out IS
            // activity on the account — the notice would be re-sent a year later
            // about whatever is left, which is the right thing to say.
            'notified_dormant_at' => null,
            'updated_at' => now(),
        ]);

        /*
        | ⚠️ ZERO CREDITS MOVED IS NOT A REFUSAL, AND THE CALLER READS THIS AS ONE.
        |
        | A seat covered by a subscription is posted as a `Consume` of ZERO
        | (011 · FR-028): the entry has to exist, because
        | `ReconcileCreditBalancesJob` measures «one consumption entry per seat of
        | a charged session» every night, and the balance must not move, because a
        | plan is a pricing shape ABOVE the credit engine rather than inside it.
        |
        | MySQL's affected-row count for an UPDATE counts rows whose values
        | actually CHANGED, so a zero movement re-posted inside the same second as
        | a previous one reports 0 — and `post()` reads a 0 here as «the floor
        | refused it» and throws `InsufficientCreditsException` about a charge of
        | nothing. SQLite counts matched rows, so it never happens locally.
        |
        | The floor is never consulted for a zero movement anyway: the predicate
        | above is added only for `credits < 0`.
        */
        return $applied > 0 || $movement->credits === 0;
    }

    /**
     * A batch, for every movement that ADDS credits.
     *
     * ⛔ IT USED TO BE «PURCHASES AND BONUSES ONLY», AND THAT LEFT TWO POSITIVE
     * MOVEMENTS WITH NO LOT: the reversal of a charge when an excuse is accepted
     * after the room closed (`EloquentSessionSeatCharges::reverse()`, an
     * `Adjustment` of +1) and a manual correction upwards through
     * `AdjustCredits`. Each raised `remaining_credits` with nothing behind it,
     * so the lots fell short of the balance: `ReconcileCreditBalancesJob`
     * reported a false `lot_remainder` every night, and — with expiry switched
     * on — that credit could never expire, because the expiry walks lots. A
     * NEGATIVE correction never opens one (the caller asks `credits > 0`), which
     * was the whole of the original worry about letting a correction be spent.
     *
     * The lot's expiry is whatever the movement carries, and the callers decide
     * it the way packages do: a purchase takes its package's validity; a bonus or
     * a manual correction carries none (the launch default, like a bonus always
     * has); and a REVERSED CHARGE goes back into the batch it was taken from —
     * it inherits the expiry of the lot(s) the charge drew, so an accepted
     * excuse neither extends nor shortens the life of the credit it returns.
     *
     * ⚠️ AND IT OPENS ALREADY REDUCED BY ANY DEBT IT IS PAYING OFF. A session
     * delivered at zero moves `remaining_credits` and draws from no lot — there
     * is nothing to draw from — which is consistent while the balance is
     * negative and invisible, because ReconcileCreditBalancesJob skips negative
     * balances for that very reason. The moment the student pays, the balance
     * turns positive with a lot still holding every credit bought, and the
     * nightly check reports it FOR EVER: every deferring student, plus every
     * prepaid student who ever had a session delivered at zero.
     *
     * The invariant restored here is `sum(credits_remaining) = max(remaining, 0)`,
     * which is what `lotsAgainstBalances()` actually asserts. `credits_total` is
     * left alone: it is the receipt, and they did buy eight.
     *
     * The debt is not written into `credit_allocations`. Those consumptions drew
     * from no lot when they happened, and minting allocations now would claim a
     * link that did not exist at the time — the same retroactive rewriting that
     * soonest-expiring-first is ordered from day one to avoid.
     */
    private function openLot(CreditTransaction $entry, CreditMovement $movement): void
    {
        /*
        | Read AFTER applyToBalance, so this is the balance including the credits
        | just added — and read from the database, because the move was an atomic
        | conditional UPDATE and the in-memory model still holds the old figure.
        */
        $remaining = (int) CreditBalance::query()
            ->withoutWorkspaceScope()
            ->whereKey($movement->balance->getKey())
            ->value('remaining_credits');

        $heldElsewhere = (int) CreditLot::query()
            ->withoutWorkspaceScope()
            ->where('credit_balance_id', $movement->balance->getKey())
            ->sum('credits_remaining');

        // Clamped at both ends: never below zero (a purchase cannot un-buy an
        // older lot), never above what was bought (a debt cannot make a lot
        // larger than its receipt).
        $survives = max(0, min($movement->credits, max(0, $remaining) - $heldElsewhere));

        CreditLot::query()->create([
            'credit_transaction_id' => $entry->getKey(),
            'credit_balance_id' => $movement->balance->getKey(),
            'workspace_id' => $movement->balance->workspace_id,
            'credits_total' => $movement->credits,
            'credits_remaining' => $survives,
            'expires_at' => $movement->expiresAt,
        ]);
    }

    /**
     * Take `$needed` credits from the oldest-usable lots (data-model §5ج).
     *
     * Soonest-expiring first, undated last — live from day one even though
     * nothing expires yet, because turning the order on later would change which
     * lot paid for which past consumption, retroactively.
     *
     * One conditional UPDATE per lot: zero rows means someone else emptied it
     * while we looked, and the answer is the next lot, never a re-read and retry.
     * Capped, because the loop is a query per lot against the NFR-012 budget.
     */
    private function drawFromLots(CreditTransaction $entry, int $needed): void
    {
        $lots = CreditLot::query()
            ->withoutWorkspaceScope()
            ->where('credit_balance_id', $entry->credit_balance_id)
            ->where('credits_remaining', '>', 0)
            ->orderByRaw('(expires_at IS NULL), expires_at, id')
            ->limit($this->settings->maxLotsPerDraw())
            ->get();

        foreach ($lots as $lot) {
            if ($needed <= 0) {
                return;
            }

            $take = min($lot->credits_remaining, $needed);

            $claimed = CreditLot::query()
                ->withoutWorkspaceScope()
                ->whereKey($lot->getKey())
                ->where('credits_remaining', '>=', $take)
                ->decrement('credits_remaining', $take);

            if ($claimed === 0) {
                continue;
            }

            // What the draw CLAIMED, not the source of truth. It cannot be
            // derived afterwards: soonest-expiry-first rewrites the answer
            // retroactively every time a sooner-expiring lot arrives.
            DB::table('credit_allocations')->insertOrIgnore([
                'consumed_transaction_id' => $entry->getKey(),
                'lot_transaction_id' => $lot->credit_transaction_id,
                'credits' => $take,
                'created_at' => now(),
            ]);

            $needed -= $take;
        }

        // Falling out with $needed > 0 is not an error: a deferring mode lets a
        // balance go below zero, and below zero there are no lots left to draw.
    }
}
