<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions;

use App\Modules\Payments\Data\AppliedDiscount;
use App\Modules\Payments\Models\Coupon;
use App\Modules\Payments\Models\CouponRedemption;
use App\Modules\Payments\Models\Order;
use App\Shared\Actions\Action;
use DomainException;

/**
 * Record a coupon's use and take one off its ceiling (spec 011 · FR-012 · FR-015).
 *
 * ⚠️ THE ROW IS WRITTEN FIRST, THE COUNTER SECOND — `CreditLedger`'s order, and
 * for its reason. Reversed, a redelivered event has its INSERT swallowed by
 * `unique(coupon_id, order_id)` and then increments the counter a second time:
 * the coupon runs out early, `redemptions_count` disagrees with `COUNT(*)` for
 * ever, and there is nothing anywhere that notices.
 *
 * ⚠️ THE CEILING IS CLAIMED BY A CONDITIONAL UPDATE, WHICH IS BOTH THE CHECK AND
 * THE CLAIM (SC-003 · NFR-010). Never `count()` then `insert()` — that is the
 * definition of the race — and never `lockForUpdate()`, a no-op on SQLite, so a
 * test built around it passes locally and proves nothing about the MySQL it will
 * run on.
 *
 * ⚠️ AND IT IS CALLED AT PURCHASE, INSIDE THE PURCHASE'S OWN TRANSACTION. The
 * three purchase routes each take a `coupon_code` and there is no column
 * carrying one between purchase and approval, so claiming at approval time would
 * need a carrier and a `refund_due`-shaped fallback for a cap that ran out in
 * between. The price of claiming here is written down rather than fixed: an
 * order later REJECTED has consumed a place on the coupon, and nothing releases
 * it. That is the safe direction — a campaign that undersells by the number of
 * abandoned bank transfers, rather than one that oversells.
 */
class RedeemCoupon extends Action
{
    public const UNDECIDED_REFUSAL = 'لديك طلب بهذا الكود لم يُبَتّ فيه بعد. أكمِل دفعه أو انتظر قرار الإدارة قبل استعمال الكود مرة أخرى.';

    public function handle(Order $order, AppliedDiscount $discount): ?CouponRedemption
    {
        $coupon = $discount->coupon;

        if ($coupon === null || $discount->isNothing()) {
            // A family discount is not a redemption: it has no code, no ceiling
            // and nothing to record beyond the amount already on the order.
            return null;
        }

        /*
        | ⛔ ONE UNDECIDED ORDER PER BUYER PER CODE. A place is claimed at
        | PURCHASE (see the class docblock), so a buyer who placed order after
        | order with one code and paid none of them drained the campaign's
        | ceiling with transfers that never came — every other buyer then read
        | «استُنفد هذا الكود». The subscription door already refuses a second
        | pending order outright (`PurchaseSubscription::guardNoPendingOrder()`);
        | the store and credits doors take any number of pending orders, which
        | is legitimate — two different books, two packages — so the rule lives
        | HERE, narrowed to the coupon and the teacher: it bites only on the
        | order that would take a SECOND place for the same buyer at the same
        | teacher while the first is undecided.
        |
        | ⚠️ AND THE PLACE IS STILL NEVER GIVEN BACK ON A REJECTION. A rejected
        | order is not dead: `acceptsReceipt()` lets its buyer upload a new
        | receipt, which returns it to `under_review` at its DISCOUNTED amount
        | (FR-032), and `ApproveOrder` then takes it. A place released at the
        | rejection would be sold twice. This guard is what bounds the drain
        | instead: one place per buyer per code while undecided.
        |
        | A check, not a claim: two purchases submitted in the same instant can
        | both pass it, which costs one extra place — the ceiling itself is
        | still claimed atomically below, so nothing is ever oversold.
        */
        // One purchase at a time per coupon, so two at once cannot both find nothing below.
        Coupon::query()->whereKey($coupon->getKey())->lockForUpdate()->first(['id']);

        $undecided = CouponRedemption::query()
            ->where('coupon_id', $coupon->getKey())
            ->where('user_id', (int) $order->user_id)
            // Per TEACHER as well: a platform code is spendable at every
            // teacher's shop (`CouponScopeTest`), and buying from two of them
            // at once is two purchases, not a drain.
            ->where('workspace_id', (int) $order->workspace_id)
            ->where('order_id', '!=', $order->getKey())
            ->whereIn('order_id', Order::query()
                ->withoutWorkspaceScope()
                ->whereIn('status', Order::awaitingDecisionStatuses())
                ->select('id'))
            // A locking read, so it sees the purchase that has just committed.
            ->lockForUpdate()
            ->first(['id']) !== null;

        if ($undecided) {
            throw new DomainException(self::UNDECIDED_REFUSAL);
        }

        $redemption = CouponRedemption::create([
            // Assigned from the ORDER, never left to the trait: this model
            // carries no `BelongsToWorkspace` precisely because every path that
            // reaches it is a buyer's, and a buyer's context is null.
            'workspace_id' => (int) $order->workspace_id,
            'coupon_id' => $coupon->getKey(),
            'user_id' => (int) $order->user_id,
            'order_id' => (int) $order->getKey(),
            'discount_minor' => $discount->amountMinor,
        ]);

        /*
        | The claim. `redemptions_count < max_redemptions` is evaluated by the
        | engine inside the same statement that moves it, so two buyers arriving
        | at the last place cannot both pass.
        |
        | `whereRaw` on two of this table's own columns — Eloquent has no
        | column-to-column comparison, and the alternative is reading the ceiling
        | into PHP first, which is the read-then-write this exists to avoid.
        */
        $claimed = Coupon::query()
            ->whereKey($coupon->getKey())
            ->where(fn ($query) => $query
                ->whereNull('max_redemptions')
                ->orWhereRaw('redemptions_count < max_redemptions'))
            ->increment('redemptions_count');

        if ($claimed === 0) {
            // Somebody took the last place between the resolver's read and this
            // statement. Throwing rolls the caller's transaction back — the
            // redemption row above included — so the buyer is refused rather
            // than charged against a coupon that had nothing left.
            throw new DomainException('استُنفد هذا الكود.');
        }

        return $redemption;
    }
}
