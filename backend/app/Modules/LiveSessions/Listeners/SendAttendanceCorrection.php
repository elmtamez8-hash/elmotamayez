<?php

declare(strict_types=1);

namespace App\Modules\LiveSessions\Listeners;

use App\Modules\LiveSessions\Actions\SendSessionReport;
use App\Modules\LiveSessions\Events\AttendanceMadeUp;
use App\Modules\LiveSessions\Events\AttendanceOverridden;
use App\Shared\Support\WorkspaceContext;

/**
 * FR-037 — a report that turned out wrong is corrected, not left standing.
 *
 * Only for rows already reported. An edit made before the delay elapses needs no
 * correction: the first report has not gone yet and will carry the new status,
 * and sending a "correction" to a guardian who received nothing is a message
 * about a message they never saw.
 */
class SendAttendanceCorrection
{
    public function __construct(
        private readonly SendSessionReport $send,
        private readonly WorkspaceContext $context,
    ) {}

    public function handle(AttendanceOverridden $event): void
    {
        if ($event->attendance->report_sent_at === null) {
            return;
        }

        $this->send->handle($event->attendance, isCorrection: true);
    }

    /**
     * 042 — the same rule for an absence the recording or the file lifted: told
     * once, and only to a guardian who was already told «غائب». Runs from a
     * queued listener, so the workspace is entered by hand.
     */
    public function handleMadeUp(AttendanceMadeUp $event): void
    {
        if ($event->attendance->report_sent_at === null) {
            return;
        }

        $this->context->forWorkspace(
            (int) $event->attendance->workspace_id,
            fn () => $this->send->handle($event->attendance, isCorrection: true),
        );
    }
}
