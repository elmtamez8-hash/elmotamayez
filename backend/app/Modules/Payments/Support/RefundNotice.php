<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Filament\Support\MoneyInput;
use App\Modules\Payments\Models\PaymentTransaction;
use App\Shared\Support\MinorUnits;
use Filament\Notifications\Notification;

/**
 * What a reversal owes, in words. Payments are transferred by hand: a reversal
 * RECORDS the amount and moves nothing, so the officer is told what to send and
 * the payer is never told that it arrived.
 */
final class RefundNotice
{
    public static function toPayer(PaymentTransaction $transaction): string
    {
        $minor = (int) $transaction->refunded_minor;

        return $minor === 0
            ? 'لا مبلغ يُردّ لأن ما دفعته استُخدم كاملاً.'
            : 'المبلغ الذي يُردّ إليك: '.self::amount($minor, (string) $transaction->currency).'. إن لم يصلك خلال أيام فتواصل مع إدارة المنصّة.';
    }

    /** Stays on screen until closed: nothing else reminds the officer to pay. */
    public static function toOfficer(string $title, int|string|null $orderId): void
    {
        $reversed = PaymentTransaction::query()
            ->withoutWorkspaceScope()
            ->where('order_id', $orderId)
            ->whereNotNull('refunded_minor')
            ->latest('id')
            ->first();
        $minor = (int) $reversed?->refunded_minor;
        $amount = self::amount($minor, (string) $reversed?->currency);

        Notification::make()
            ->warning()
            ->title($title)
            ->body($minor === 0
                ? 'لا مبلغ يُردّ.'
                : 'حوِّل إلى المشتري '.$amount.' بنفسك: المنصّة سجّلت المبلغ ولا تحوّله.')
            ->persistent()
            ->send();
    }

    private static function amount(int $minor, string $currency): string
    {
        return (string) MinorUnits::display($minor, MoneyInput::currencyLabel($currency));
    }
}
