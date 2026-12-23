<?php

declare(strict_types=1);

namespace App\Modules\LiveSessions\Actions;

use App\Models\User;
use App\Modules\LiveSessions\Enums\AttendanceSource;
use App\Modules\LiveSessions\Enums\AttendanceStatus;
use App\Modules\LiveSessions\Exceptions\BroadcastProviderUnavailable;
use App\Modules\LiveSessions\Exceptions\UnsupportedCapability;
use App\Modules\LiveSessions\Models\Attendance;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\LiveSessions\Support\AttendanceLadder;
use App\Modules\LiveSessions\Support\BroadcastProviderResolver;
use App\Modules\LiveSessions\Support\RoomRevocation;
use App\Modules\LiveSessions\Support\SessionSettings;
use App\Shared\Actions\Action;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * The heartbeat, and the whole of attendance.
 *
 * The room's client posts here every `presence_interval_seconds`, and the server
 * does the arithmetic. No provider webhook is involved (research §R3) — three
 * things follow from that, and each is a requirement rather than a preference:
 *
 *  - the register is buildable and provable before any broadcast contract is
 *    signed, because none of it passes through a provider;
 *  - a lost message cannot leave someone "in the room" forever in a report that
 *    goes to their guardian — a stopped heartbeat simply stops crediting time,
 *    which is exactly what happened;
 *  - swapping providers later does not rewrite the largest logic in the phase.
 *
 * One line does the accumulating:
 *
 *     stay_seconds += min(now − last_ping_at, 2 × interval)
 *
 * and three required behaviours fall out of it together:
 *
 *  - two devices at once do NOT double the time (FR-024): each ping measures
 *    from the last ping by ANY device, so the sum is wall-clock;
 *  - leaving and returning aggregates into one stay rather than two rows;
 *  - a long disconnection is not credited, because the cap is two intervals —
 *    one missed beat is forgiven, an hour away is not attendance.
 */
class RecordPresencePing extends Action
{
    public function __construct(
        private readonly SessionSettings $settings,
        private readonly AttendanceLadder $ladder,
        private readonly RoomRevocation $revocation,
        private readonly BroadcastProviderResolver $providers,
    ) {}

    public function handle(ClassSession $session, User $user): Attendance
    {
        $now = CarbonImmutable::now();

        $attendance = DB::transaction(function () use ($session, $user, $now): Attendance {
            // ⚠️ Unscoped read: under the scope a stamped student finds no row,
            // inserts a second one and collides with the unique index on the
            // next beat. The write carries `workspace_id` explicitly below.
            $attendance = Attendance::query()->withoutWorkspaceScope()->firstOrCreate(
                [
                    'class_session_id' => $session->getKey(),
                    'student_user_id' => $user->getKey(),
                ],
                [
                    'workspace_id' => $session->workspace_id,
                    // Absent until a ping says otherwise — the safe direction:
                    // a row that starts Present and is never corrected credits
                    // attendance nobody attended.
                    'status' => AttendanceStatus::Absent,
                    'auto_status' => AttendanceStatus::Absent,
                    'source' => AttendanceSource::Automatic,
                    'stay_seconds' => 0,
                ],
            );

            $credit = $this->creditFor($attendance, $session, $now);

            $firstJoinedAt = $attendance->first_joined_at ?? $now;
            $staySeconds = $attendance->stay_seconds + $credit;

            $attendance->forceFill([
                'first_joined_at' => $firstJoinedAt,
                'last_ping_at' => $now,
                'stay_seconds' => $staySeconds,
                ...$this->automaticStatus($attendance, $session, $firstJoinedAt, $staySeconds),
            ])->save();

            return $attendance;
        });

        $this->witnessHost($session, $user, $attendance);

        return $attendance;
    }

    /**
     * The register is still built from beats alone. This asks the provider ONE
     * question, about the host only and only until the answer is yes: were they
     * ever really in the room? `CloseClassSession` reads it before anybody is
     * charged or paid. An outage leaves it unanswered and the next beat asks
     * again — it never fails the beat.
     *
     * ⚠️ OUTSIDE THE TRANSACTION: it is a network call.
     */
    private function witnessHost(ClassSession $session, User $user, Attendance $attendance): void
    {
        if ($attendance->broadcast_seen_at !== null || $session->broadcast_provider === null) {
            return;
        }

        if (! $this->revocation->isHost($session, $user)) {
            return;
        }

        try {
            $seen = $this->providers->for($session)->isInRoom($session, $user);
        } catch (UnsupportedCapability|BroadcastProviderUnavailable) {
            return;
        }

        if ($seen) {
            $attendance->forceFill(['broadcast_seen_at' => now()])->save();
        }
    }

    /**
     * The ladder's verdict, and whether it is allowed to touch `status`.
     *
     * `auto_status` always records what the system worked out, even when a
     * teacher has overridden the visible mark (FR-025). But the override wins
     * on `status` — a manual mark that a later heartbeat silently undid would
     * make overriding pointless.
     *
     * @return array<string, AttendanceStatus>
     */
    private function automaticStatus(
        Attendance $attendance,
        ClassSession $session,
        // DateTimeInterface, not CarbonImmutable: a value read back off the model
        // arrives as Illuminate's mutable Carbon, and the ladder only ever
        // compares it.
        DateTimeInterface $firstJoinedAt,
        int $staySeconds,
    ): array {
        $verdict = $this->ladder->statusFor($session, $firstJoinedAt, $staySeconds);

        $fields = ['auto_status' => $verdict];

        if ($attendance->source === AttendanceSource::Automatic) {
            $fields['status'] = $verdict;
        }

        return $fields;
    }

    /**
     * How many seconds this ping is worth.
     *
     * The first ping of a stay is worth nothing: no time has been spent yet, and
     * crediting the interval up front would pay for attendance that has not
     * happened.
     *
     * ⛔ AND TIME BEFORE THE LESSON IS WORTH NOTHING. The join window opens a
     * quarter of an hour early, and every second of it was counted: a short
     * lesson was «taught» before its own start, and a one-hour lesson needed
     * only half an hour of teaching. The other end is deliberately open — a
     * teacher who began late and ran over really was teaching.
     */
    private function creditFor(Attendance $attendance, ClassSession $session, CarbonImmutable $now): int
    {
        if ($attendance->last_ping_at === null) {
            return 0;
        }

        $from = $attendance->last_ping_at->max($session->starts_at);
        $elapsed = (int) $from->diffInSeconds($now, false);

        return max(0, min($elapsed, $this->settings->maxPingCreditSeconds()));
    }
}
