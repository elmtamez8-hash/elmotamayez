<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions;

use App\Models\User;
use App\Modules\Learning\Models\Enrollment;
use App\Modules\Notifications\Actions\DispatchNotification;
use App\Modules\Notifications\Data\NotificationRequest;
use App\Modules\Notifications\Support\NotificationType;
use App\Modules\Payments\Data\SubscriptionIntent;
use App\Modules\Payments\Enums\OrderStatus;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Enums\SubscriptionStatus;
use App\Modules\Payments\Models\Order;
use App\Modules\Payments\Models\PaymentTransaction;
use App\Modules\Payments\Models\Subscription;
use App\Modules\Payments\Support\EffectiveSubscriptionEnd;
use App\Modules\Payments\Support\SubscriptionAccess;
use App\Modules\Payments\Support\SubscriptionRefund;
use App\Shared\Actions\Action;
use App\Shared\Events\CourseAccessWithdrawn;
use App\Shared\Traits\LogsActivity;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Undo a subscription purchase (FR-029 · and the production caller
 * `PaymentReversed` never had).
 *
 * ⚠️ «CANCEL» HERE MEANS «UNDO», AND THAT IS A CONSEQUENCE OF THE DESIGN RATHER
 * THAN A POLICY CHOICE. Nothing in this product auto-renews: one subscription is
 * one order for one period, so a student who simply does not want another month
 * has nothing to cancel — they stop buying. What is left for this Action is the
 * case where the purchase itself is being taken back, and taking a purchase back
 * without returning the money is not a cancellation, it is a forfeiture. So the
 * access stops and the captured payment is reversed, together, in that order.
 *
 * ⛔ IT REFUNDS THE UNUSED PART ONLY (owner decision 2026-09-27). This paragraph
 * used to say «deliberately NO PRORATION — no rule about what a day is worth has
 * been approved». The rule is approved now, and it lives in ONE place,
 * {@see SubscriptionRefund::forCancellation()}: unused days (from the
 * cancellation date, which counts as unused, through the last day) ÷ the plan's
 * length × what was captured, floored to the minor unit. The captured payment
 * is still reversed as one act; `ReversePayment` records how much of it goes
 * back (`payment_transactions.refunded_minor`), and the rest is the used part
 * the platform keeps — out of which the teacher was already paid for every
 * session delivered. No teaching unit is reversed here.
 *
 * ⚠️ AND IT TOUCHES NOTHING BUT THIS ORDER (FR-029). A student's older debts,
 * their credit balance, and any other subscription are all outside the two
 * statements below — which is the whole of what «cancelling must not wipe an
 * existing prior course's dues» requires, achieved by not writing to them rather
 * than by remembering not to.
 *
 * ⚠️ THE CLAIM IS A CONDITIONAL UPDATE. Two taps on one button would otherwise
 * both read `active`, both proceed, and both call `ReversePayment` — the second
 * throwing from inside a queue worker over a payment the first already reversed,
 * or worse succeeding against a second capture. The loser affects zero rows and
 * is told the decision was already taken.
 */
class CancelSubscription extends Action
{
    use LogsActivity;

    public function __construct(
        private readonly ReversePayment $reverse,
        private readonly EffectiveSubscriptionEnd $ends,
        private readonly DispatchNotification $notify,
        private readonly SubscriptionRefund $refunds,
    ) {}

    /**
     * What cancelling this subscription NOW would give back — the number the
     * officer is shown before confirming, from the same rule `handle()` applies.
     * Null: nothing was captured, so nothing goes back.
     *
     * @return array{refund_minor: int, unused_days: int, total_days: int, paid_minor: int}|null
     */
    public function refundPreview(Subscription $subscription): ?array
    {
        $captured = $this->capturedFor($subscription);

        return $captured === null
            ? null
            : $this->refunds->forCancellation($subscription, (int) $captured->amount_minor);
    }

    /**
     * @param  User|null  $by  the officer, whose name the group history carries.
     *                         Null keeps the group place: a removal needs an actor.
     */
    public function handle(Subscription $subscription, string $reason, ?User $by = null): Subscription
    {
        /*
        | ⚠️ ONE TRANSACTION, AND THE REASON IS THE LAST STATEMENT IN IT.
        |
        | The claim, the hand-back, the close and the reversal used to be four
        | independent writes. When `ReversePayment` threw — a capture another
        | door reversed a moment earlier, a deadlock — the subscription was
        | already `cancelled` and its enrolments `expired`, the money was still
        | captured, and the retry died on its own claim («غير سارٍ أصلاً»): access
        | taken, payment kept, and no button left that could finish the job.
        |
        | Inside one transaction the conditional UPDATE claim rolls back WITH the
        | failure, so the subscription is `active` again and the same button
        | retries the whole thing. A concurrent second press still loses cleanly:
        | it waits on the row the winner claimed and then updates zero rows.
        | Nothing leaks out of a rolled-back attempt, because every listener on
        | `SubscriptionEnded` and `PaymentReversed` is `ShouldQueueAfterCommit`.
        |
        | A transaction rather than a reordering: reversing first and closing
        | second has the mirror failure — money returned, access still open.
        | `ReverseCourseOrder` makes the same choice for the same pair.
        */
        DB::transaction(function () use ($subscription, $reason, $by): void {
            $claimed = Subscription::query()
                ->withoutWorkspaceScope()
                ->whereKey($subscription->getKey())
                ->where('status', SubscriptionStatus::Active->value)
                ->update([
                    'status' => SubscriptionStatus::Cancelled->value,
                    'cancelled_at' => now(),
                ]);

            if ($claimed === 0) {
                throw new DomainException('هذا الاشتراك غير سارٍ أصلاً.');
            }

            $subscription->refresh();

            // The same shutting the nightly sweep does, through the same file:
            // cancelled and expired are two reasons for one act, and two spellings
            // of it drift silently in the direction of access that never stops.
            //
            // ⛔ BUT FIRST, HAND BACK WHAT A STILL-RUNNING MONTH PAID FOR. A renewal
            // takes the enrolment row at APPROVAL, before its own start date, so
            // cancelling it closed the month the student is still inside (verified
            // 2026-09-25). Only rows no live subscription covers are closed below.
            SubscriptionAccess::handBackToRunning($subscription);

            // Read before the close, and after the hand-back: exactly the courses
            // this cancellation takes away. One bought outright, or carried by
            // another running subscription, is not among them.
            $withdrawn = array_values(array_unique(array_map('intval', Enrollment::query()
                ->withoutWorkspaceScope()
                ->where('order_id', $subscription->order_id)
                ->where('source', 'subscription')
                ->whereIn('status', Enrollment::GRANTING_STATUSES)
                ->pluck('course_id')
                ->all())));

            SubscriptionAccess::close($subscription);

            // Owner decision 2026-12-27: a cancelled and refunded student leaves
            // the group too. Expiry does not fire this, so a renewal keeps its place.
            if ($by !== null && $withdrawn !== []) {
                CourseAccessWithdrawn::dispatch(
                    (int) $subscription->workspace_id,
                    (int) $subscription->student_user_id,
                    $withdrawn,
                    (int) $by->getKey(),
                );
            }

            /*
            | ⛔ AND THE MIRROR: CANCELLING THE RUNNING MONTH AFTER ITS RENEWAL WAS
            | BOUGHT (owner decision 2026-09-25). The renewal already holds the
            | enrolment row, so nothing above closes anything — but its window was
            | dated from the end of THIS month, which no longer exists. It now
            | starts today, same length: no gap in access, no free month, and no
            | seat in between charged to credits as «not covered».
            */
            foreach ($this->ends->startRenewalsOfCancelled($subscription) as $renewal) {
                // After commit: a message about dates a rollback would undo is
                // a message about something that did not happen.
                DB::afterCommit(fn () => $this->announceRedated($renewal));
            }

            /*
            | ⚠️ THE ORDER IS CANCELLED TOO, as `ReverseCourseOrder` cancels its
            | own: a reversed payment on an order still reading «معتمَد» is two
            | screens disagreeing about one purchase. A gateway order never moved
            | to `approved` (the capture door does not pass through
            | `ApproveOrder`), so any order still standing is taken; the claim on
            | the subscription above already decided the race.
            */
            Order::query()
                ->withoutWorkspaceScope()
                ->whereKey($subscription->order_id)
                ->whereIn('status', [OrderStatus::Approved->value, ...Order::awaitingDecisionStatuses()])
                ->update(['status' => OrderStatus::Cancelled->value]);

            $captured = $this->capturedFor($subscription);

            // Measured at the cancellation instant the claim just wrote, so the
            // officer's preview and the recorded refund agree on the day.
            $refund = $captured === null
                ? null
                : $this->refunds->forCancellation(
                    $subscription,
                    (int) $captured->amount_minor,
                    $subscription->cancelled_at ?? now(),
                );

            $this->logActivity('subscription.cancelled', $subscription, [
                'order_id' => $subscription->order_id,
                'reason' => $reason,
                'refund_minor' => $refund['refund_minor'] ?? 0,
                'unused_days' => $refund['unused_days'] ?? 0,
                'total_days' => $refund['total_days'] ?? 0,
            ]);

            /*
            | ⚠️ THE REVERSAL IS WHAT MAKES `PaymentReversed` REACHABLE AT ALL.
            | `ReversePayment` has fired that event since 006 and no file in the tree
            | ever called it — so `ReverseReferralAward`, and every other listener
            | bound to it, was correctly wired to a door with nothing on the other
            | side, and SC-007 was proved only by tests dispatching the event by
            | hand. This is the production entrance.
            |
            | A subscription approved manually always has a captured transaction
            | (`ApproveOrder` mints one). A gateway one may not — a purchase
            | cancelled before the money ever arrived has an order and no capture —
            | and that is not an error: there is nothing to give back.
            */
            if ($captured !== null) {
                $this->reverse->handle($captured, $reason, $refund['refund_minor']);
            }
        });

        return $subscription;
    }

    private function capturedFor(Subscription $subscription): ?PaymentTransaction
    {
        return PaymentTransaction::query()
            ->withoutWorkspaceScope()
            ->where('order_id', $subscription->order_id)
            ->where('status', PaymentStatus::Captured->value)
            ->first();
    }

    /**
     * «Your renewal now starts today» — the activation notice the student holds
     * names dates that no longer exist (owner decision 2026-09-25).
     */
    private function announceRedated(Subscription $renewal): void
    {
        $order = Order::query()->withoutWorkspaceScope()->find($renewal->order_id);
        $student = $order?->user;

        if ($order === null || $student === null) {
            return;
        }

        $intent = SubscriptionIntent::fromOrder($order);

        $this->notify->handle(new NotificationRequest(
            recipient: $student,
            type: NotificationType::SubscriptionRedated,
            variables: [
                // Never empty: `TemplateRenderer` drops a message whose
                // variable is present but blank.
                'plan_title' => $intent->planTitle ?? 'اشتراكك',
                'teacher_name' => $intent->teacherName ?? 'مدرّسك',
                'starts_on' => CarbonImmutable::parse($renewal->starts_on)->toDateString(),
                'ends_on' => CarbonImmutable::parse($renewal->effective_ends_on)->toDateString(),
            ],
            actionUrl: '/schedule',
            subject: $student,
            workspaceId: (int) $renewal->workspace_id,
        ));
    }
}
