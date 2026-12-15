<?php

declare(strict_types=1);

namespace App\Modules\LiveSessions\Listeners;

use App\Models\User;
use App\Modules\LiveSessions\Events\SessionCancelled;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\LiveSessions\Support\SessionSettings;
use App\Modules\Notifications\Actions\DispatchNotification;
use App\Modules\Notifications\Data\NotificationRequest;
use App\Modules\Notifications\Support\NotificationType;
use App\Shared\Support\WorkspaceContext;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;

/**
 * Everyone who held a seat is told the session will not happen (FR-006 · FR-040).
 *
 * One listener for both endings — called off by the teacher, suspended by a
 * freeze — because from the seat's point of view they are the same news, and the
 * reason line is what distinguishes them. A second listener would be a second
 * place to forget the guardians.
 *
 * The audience comes from the event, not from a query. By the time this runs the
 * seats have been released, so reading the bookings here would find one
 * undifferentiated pile and tell the student who cancelled last month that their
 * session is off — a message about an hour they had already given up.
 *
 * ⚠️ QUEUED, AND AFTER COMMIT. It ran inside the teacher's request, so a
 * workspace freeze — every session in its window, every seat in each, every
 * guardian of every seat — wrote all of those notifications before the request
 * could return. `ShouldQueueAfterCommit`, never `ShouldQueue` +
 * `ShouldHandleEventsAfterCommit` (docs/gotchas/assessments.md): only the first
 * keeps an outer rollback from announcing a cancellation that never happened.
 * A worker carries no request's workspace, so the sends run inside
 * `forWorkspace()` — never `set()`, which would leak into the next job.
 */
class NotifySeatHolders implements ShouldQueueAfterCommit
{
    /** A session deleted before the job ran has no title left to announce. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(
        private readonly DispatchNotification $dispatch,
        private readonly SessionSettings $settings,
        private readonly WorkspaceContext $context,
    ) {}

    public function handle(SessionCancelled $event): void
    {
        $session = $event->session;

        if ($event->seatHolderIds === []) {
            return;
        }

        $this->context->forWorkspace((int) $session->workspace_id, function () use ($event, $session): void {
            $this->notifyEach($event, $session);
        });
    }

    private function notifyEach(SessionCancelled $event, ClassSession $session): void
    {
        $students = User::query()->whereIn('id', $event->seatHolderIds)->get();

        foreach ($students as $student) {
            // Each seat holder's own clock, zone named — computed INSIDE the loop,
            // because two holders of one seat list may be in two countries.
            $startsAt = $this->settings->formatFor($student, $session->starts_at);

            $this->dispatch->handle(new NotificationRequest(
                recipient: $student,
                type: NotificationType::SessionCancelled,
                variables: [
                    'title' => $session->title,
                    'starts_at' => $startsAt,
                    // Never empty: the template refuses a blank variable, and a
                    // seat taken away without a reason is the message that
                    // generates the support ticket it was meant to prevent.
                    'reason' => $event->reason ?? 'لم يُذكر سبب.',
                ],
                actionUrl: '/schedule',
                subject: $student,
                workspaceId: (int) $session->workspace_id,
            ));
        }
    }
}
