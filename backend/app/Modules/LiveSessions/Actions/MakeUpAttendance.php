<?php

declare(strict_types=1);

namespace App\Modules\LiveSessions\Actions;

use App\Models\User;
use App\Modules\LiveSessions\Enums\AttendanceSource;
use App\Modules\LiveSessions\Enums\AttendanceStatus;
use App\Modules\LiveSessions\Events\AttendanceMadeUp;
use App\Modules\LiveSessions\Models\Attendance;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\LiveSessions\Support\SessionSettings;
use App\Shared\Actions\Action;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Lifts an absence because the student really watched the recording or took the
 * session's file (spec 042).
 *
 * ONE conditional UPDATE: who may be lifted is in its WHERE
 * ({@see Attendance::scopeCanBeMadeUp()}), so a teacher's mark written a moment
 * earlier always wins and a repeated event changes nothing. It never creates a
 * row — somebody with no line in the register held no seat.
 *
 * ⛔ IT MOVES NO MONEY AND NO POINTS. It touches neither `first_joined_at` nor
 * `credit_verdict_at`, which are what pay and charges read, and its sources are
 * outside `AttendanceSource::inPersonValues()`.
 */
class MakeUpAttendance extends Action
{
    public function __construct(private readonly SessionSettings $settings) {}

    /** @param CarbonInterface $occurredAt when they did it — never when the queue got to it */
    public function handle(
        ClassSession $session,
        User $student,
        AttendanceSource $source,
        CarbonInterface $occurredAt,
    ): bool {
        $deadline = $this->settings->makeUpDeadline($session);

        if (! $source->isMadeUp() || $deadline === null || $occurredAt->greaterThan($deadline)) {
            return false;
        }

        $row = Attendance::withoutWorkspaceScope()
            ->where('class_session_id', $session->getKey())
            ->where('student_user_id', $student->getKey());

        $lifted = (clone $row)->canBeMadeUp($session)->update([
            'status' => AttendanceStatus::Present->value,
            'source' => $source->value,
            // A row born from a host action carries no verdict; the register must
            // still say what the system first held.
            'auto_status' => DB::raw("COALESCE(auto_status, '".AttendanceStatus::Absent->value."')"),
            'made_up_at' => $occurredAt,
        ]);

        if ($lifted === 0) {
            return false;
        }

        AttendanceMadeUp::dispatch($row->firstOrFail());

        return true;
    }
}
