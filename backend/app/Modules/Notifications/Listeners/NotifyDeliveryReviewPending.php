<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Listeners;

use App\Models\User;
use App\Modules\LiveSessions\Events\DeliveryReviewRequested;
use App\Modules\LiveSessions\Filament\Pages\ReviewUnprovenSessions;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\Notifications\Actions\DispatchNotification;
use App\Modules\Notifications\Data\NotificationRequest;
use App\Modules\Notifications\Support\NotificationType;
use App\Modules\Tenancy\Support\Permissions;
use App\Modules\Tenancy\Support\PlatformStaffDirectory;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;

/**
 * Tells the officers who can open «حصص تنتظر المراجعة» that a lesson joined it.
 *
 * The permission is the page's own (`ReviewUnprovenSessions::canAccess()`).
 */
class NotifyDeliveryReviewPending implements ShouldQueueAfterCommit
{
    public function __construct(
        private readonly DispatchNotification $dispatch,
        private readonly PlatformStaffDirectory $staff,
    ) {}

    public function handle(DeliveryReviewRequested $event): void
    {
        $session = $event->session;

        // Unscoped: the worker may carry another workspace, and an empty
        // variable drops the whole message.
        $course = $session->course()->withoutGlobalScopes()->value('title');
        $teacherId = $session->teacherProfile()->withoutGlobalScopes()->value('user_id');
        $teacher = User::query()->whereKey($teacherId)->first()?->name;

        foreach ($this->staff->decidersFor(Permissions::SETTLEMENT_PAYOUT_EXECUTE) as $officer) {
            $this->dispatch->handle(new NotificationRequest(
                recipient: $officer,
                type: NotificationType::DeliveryReviewPending,
                variables: [
                    'course' => is_string($course) && $course !== '' ? $course : 'بلا كورس',
                    'teacher_name' => is_string($teacher) && $teacher !== '' ? $teacher : 'المدرّس',
                ],
                actionUrl: ReviewUnprovenSessions::getUrl(isAbsolute: false, panel: 'admin'),
                sourceType: ClassSession::class,
                sourceId: (int) $session->getKey(),
            ));
        }
    }
}
