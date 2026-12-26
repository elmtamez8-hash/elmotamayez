<?php

declare(strict_types=1);

use App\Modules\Notifications\Models\MessageTemplate;
use App\Modules\Notifications\Support\NotificationType;
use Illuminate\Database\Migrations\Migration;

/**
 * The payer reads how much comes back, and is no longer told that it came back.
 * Conditional on the shipped text, so a wording an officer wrote is left alone.
 */
return new class extends Migration
{
    public const SHIPPED_BODY = 'أُعيدت دفعة سابقة كنت قد سدّدتها. السبب: {{ reason }}. قد يتوقّف الحجز حتى تُسوّى، وفريق الأكاديمية على تواصل معك.';

    public function up(): void
    {
        MessageTemplate::query()
            ->where('type', NotificationType::PaymentReversed->value)
            ->get()
            ->each(function (MessageTemplate $template): void {
                if ($template->body === self::SHIPPED_BODY) {
                    $template->forceFill([
                        'title' => 'أُلغيت دفعة وسُجِّل ردّها',
                        'body' => 'أُلغي طلب سبق أن دفعت ثمنه، وتوقّف ما كان يفتحه لك. {{ refund }} السبب: {{ reason }}.',
                        'variables' => ['refund', 'reason'],
                    ])->save();
                }
            });
    }

    public function down(): void {}
};
