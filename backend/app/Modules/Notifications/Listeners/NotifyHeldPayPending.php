<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Listeners;

use App\Models\User;
use App\Modules\Notifications\Actions\DispatchNotification;
use App\Modules\Notifications\Data\NotificationRequest;
use App\Modules\Notifications\Support\NotificationType;
use App\Modules\Settlement\Events\TeachingUnitsHeld;
use App\Modules\Settlement\Filament\Pages\ReviewHeldUnits;
use App\Modules\Settlement\Models\TeachingUnit;
use App\Modules\Tenancy\Support\Permissions;
use App\Modules\Tenancy\Support\PlatformStaffDirectory;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;

/** Tells whoever can open «أجور تنتظر المراجعة» (its own permission) that it is no longer empty. */
class NotifyHeldPayPending implements ShouldQueueAfterCommit
{
    public function __construct(
        private readonly DispatchNotification $dispatch,
        private readonly PlatformStaffDirectory $staff,
    ) {}

    public function handle(TeachingUnitsHeld $event): void
    {
        // Unscoped: the worker may carry another workspace.
        $teacherId = $event->unit->teacherProfile()->withoutGlobalScopes()->value('user_id');
        $teacher = User::query()->whereKey($teacherId)->first()?->name;

        foreach ($this->staff->decidersFor(Permissions::SETTLEMENT_PAYOUT_EXECUTE) as $officer) {
            $this->dispatch->handle(new NotificationRequest(
                recipient: $officer,
                type: NotificationType::HeldPayPending,
                variables: ['teacher_name' => is_string($teacher) && $teacher !== '' ? $teacher : 'المدرّس'],
                actionUrl: ReviewHeldUnits::getUrl(isAbsolute: false, panel: 'admin'),
                sourceType: TeachingUnit::class,
                sourceId: (int) $event->unit->getKey(),
            ));
        }
    }
}
