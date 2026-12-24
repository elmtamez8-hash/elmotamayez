<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions;

use App\Models\User;
use App\Modules\Payments\Enums\OrderKind;
use App\Modules\Payments\Enums\PaymentMethod;
use App\Modules\Payments\Events\ReceiptUploaded;
use App\Modules\Payments\Models\Order;
use App\Modules\Payments\Support\CouponPlaces;
use App\Modules\Tenancy\Support\Permissions;
use App\Shared\Actions\Action;
use App\Shared\Traits\LogsActivity;
use DomainException;
use Illuminate\Http\UploadedFile;

/**
 * The first step of the declared receipt path: uploaded → under review (FR-020).
 *
 * ⚠️ THE DECIDED STATES REFUSE A RECEIPT, and that refusal is the half of FR-020
 * nothing enforced before. A "declared path" whose last step can be walked
 * backwards is not a path: a payer who uploads a second image onto an order
 * already approved would replace the document the approver actually read, and
 * the audit trail would show an approval of a file that arrived after it.
 *
 * ⚠️ THE METHOD IS RECORDED HERE AND CARRIED ON THE ORDER, not on the
 * transaction — because on the manual path no transaction exists yet. The payer
 * is the only person who knows whether they used a bank wire or a mobile wallet,
 * and the approver reading a statement weeks later is exactly who needs the
 * answer (FR-018). {@see ApproveOrder} copies it onto the transaction it mints.
 */
class UploadPaymentReceipt extends Action
{
    use LogsActivity;

    public function __construct(
        private readonly CouponPlaces $couponPlaces,
        private readonly PurchaseCredits $credits,
        private readonly PurchaseSubscription $subscriptions,
    ) {}

    /**
     * @param  PaymentMethod  $method  what the payer actually did. `Gateway` is
     *                                 refused: a gateway payment produces its own
     *                                 transaction and needs no receipt at all,
     *                                 and accepting the claim here would let a
     *                                 payer label a wire as a settled card.
     */
    /** Every receipt is kept as the record of what was decided on, so their number is bounded. */
    private const MAX_RECEIPTS = 10;

    public function handle(
        Order $order,
        UploadedFile $file,
        User $user,
        PaymentMethod $method = PaymentMethod::BankTransfer,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): Order {
        /*
        | 024 · FR-007 — and the rule lives HERE, not only in the policy.
        |
        | The receipt often arrives on WhatsApp from a student who never opened
        | the product, so the officer creating the order is the one holding the
        | image. Widening `OrderPolicy::uploadReceipt()` alone left this line
        | refusing them one layer down: 403 became 422, which reads as a broken
        | upload rather than a refused one. The Action is the entry point Filament
        | and any console command share, so it is where the rule has to be true.
        */
        /*
        | ⚠️ **ومن أنشأَه نيابةً عن صاحبِه هو من يحملُ الإيصال.** وليُّ الأمرِ هو من
        | حوّلَ المبلغَ، والطلبُ باسمِ ابنِه — فشرطٌ على `user_id` وحدَه يخلقُ طلباً
        | لا يستطيعُ دافعُه أن يدفعَه: يُنشَأُ ثمّ يُرفَضُ رفعُ إيصالِه، ويبقى
        | `pending` إلى الأبد. نفسُ السببِ الذي وسَّعَ هذا السطرَ للموظّفِ في ٠٢٤.
        */
        if ($order->user_id !== $user->getKey()
            && $order->granted_by !== $user->getKey()
            && ! ($order->requiresPlatformApproval() && $user->can(Permissions::BILLING_PURCHASE_APPROVE))) {
            throw new DomainException('لا يمكنك رفع إيصال إلا على طلباتك أنت، أو على طلب أنشأته نيابةً عن صاحبه.');
        }

        if (! $order->acceptsReceipt()) {
            throw new DomainException('لا يمكن رفع إيصال على طلب صدر فيه قرار بالفعل.');
        }

        if ($order->getMedia('receipt')->count() >= self::MAX_RECEIPTS) {
            throw new DomainException('بلغ هذا الطلب الحد الأقصى من الإيصالات. تواصل مع إدارة المنصة لإكماله.');
        }

        if ($method === PaymentMethod::Gateway) {
            throw new DomainException('الدفع عبر البوابة لا يحتاج إيصالاً.');
        }

        /*
        | ⛔ A REJECTED ORDER GAVE ITS COUPON PLACE BACK (owner decision
        | 2026-10-29), so answering it again takes one again — before the file is
        | kept, so a code that ran out in between refuses the upload and leaves
        | nothing behind.
        */
        if ($order->status === 'rejected') {
            $this->assertMayReopen($order, $user);
        }

        // Asked whatever the status read above says: a rejection landing
        // between that read and this line has already released the place, and
        // `reclaim()` is a no-op for a place still held.
        $this->couponPlaces->reclaim($order);

        $order->addMedia($file)->toMediaCollection('receipt');

        /*
        | ⚠️ A REJECTED ORDER COMES BACK TO `under_review`, NOT TO A NEW ORDER
        | (027 · FR-032). The refusal reason, the amount that was quoted and the
        | subscription snapshot all live on this row; starting again would lose
        | all three and put a second pending order beside the first. Both decision
        | Actions claim on `whereIn('pending','under_review')`, so a re-opened
        | order is decidable again by exactly the same path.
        |
        | ⚠️ AND `rejection_reason` IS CLEARED. Left standing it reads, beside a
        | fresh receipt, as though the new one had already been refused.
        */
        $order->update([
            'status' => 'under_review',
            'rejection_reason' => null,
            'metadata' => [...($order->metadata ?? []), 'method' => $method->value],
        ]);

        $order->refresh();

        $this->logActivity('receipt.uploaded', $order, [
            'method' => $method->value,
            // The two fields FR-024 names, and the reason this Action grew a
            // LogsActivity it never had: an approval trail that records who
            // decided but not who submitted stops one link short of the payer.
            'ip_address' => $ipAddress,
            'user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 255),
        ]);

        ReceiptUploaded::dispatch($order, $user);

        return $order;
    }

    /**
     * A rejected order may be answered however old it is (owner decision 2026-12-24), but
     * it counted for nothing while it lay rejected, so what was bought since is asked now.
     */
    private function assertMayReopen(Order $order, User $actor): void
    {
        $student = $order->user;

        $onBehalf = $student->is($actor) ? null : $actor;

        if ($order->kind === OrderKind::Subscription) {
            $this->subscriptions->guardNoPendingOrder($student, (int) $order->workspace_id, $onBehalf !== null);
        }

        if ($order->kind === OrderKind::Credits) {
            $this->credits->assertMayReopen($order, $student, $onBehalf);
        }
    }
}
