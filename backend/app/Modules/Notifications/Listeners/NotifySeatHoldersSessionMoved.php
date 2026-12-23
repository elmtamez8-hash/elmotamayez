<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Listeners;

use App\Models\User;
use App\Modules\LiveSessions\Events\SessionMoved;
use App\Modules\Notifications\Actions\DispatchNotification;
use App\Modules\Notifications\Data\NotificationRequest;
use App\Modules\Notifications\Support\NotificationType;
use App\Shared\Support\UserClock;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;

/**
 * «تغيّر موعد حصتك» — the same message an approved reschedule request sends, for
 * a move nobody asked for.
 *
 * ⚠️ UNTIL THIS A DIRECT EDIT TOLD NOBODY, and the students learned the new hour
 * by opening the timetable. The TYPE is the existing one: a new type with no
 * template row in production is dropped in silence.
 */
class NotifySeatHoldersSessionMoved implements ShouldQueueAfterCommit
{
    /** A session deleted before the job ran has no title left to announce. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(
        private readonly DispatchNotification $dispatch,
    ) {}

    public function handle(SessionMoved $event): void
    {
        $session = $event->session;
        $teacher = $session->teacherProfile?->user;

        foreach (User::query()->whereIn('id', $event->seatHolderIds)->get() as $student) {
            $this->dispatch->handle(new NotificationRequest(
                recipient: $student,
                type: NotificationType::SessionRescheduled,
                variables: [
                    'title' => $session->title,
                    // Per holder: two holders of one lesson may be in two zones.
                    'from_time' => UserClock::formatBoth($student, $teacher, $event->previousStart, 'المدرّس'),
                    'to_time' => UserClock::formatBoth($student, $teacher, $session->starts_at, 'المدرّس'),
                ],
                actionUrl: '/schedule',
                subject: $student,
                workspaceId: (int) $session->workspace_id,
            ));
        }
    }
}
