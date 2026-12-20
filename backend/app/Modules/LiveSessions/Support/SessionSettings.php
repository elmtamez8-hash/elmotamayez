<?php

declare(strict_types=1);

namespace App\Modules\LiveSessions\Support;

use App\Models\User;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\Tenancy\Support\PlatformSettings;
use App\Shared\Support\UserClock;
use Carbon\CarbonInterface;
use DateTimeInterface;

/**
 * The one place the phase's numbers come from.
 *
 * FR-021أ forbids hard-coding the ladder's thresholds, so no Action may reach
 * for config() directly. Every value is a `platform_settings` row an operator
 * edits from the panel, falling back to config/sessions.php.
 *
 * The ratio-based values are resolved against a specific session's length here
 * rather than at each call site: "half the session" is one rule, and four
 * copies of `duration * ratio` are four chances to round it differently.
 */
class SessionSettings
{
    /**
     * The PLATFORM's zone — the one day boundaries are counted in: a billing day,
     * a freeze day, a gamification week, the scheduler's «Sunday dawn».
     *
     * ⛔ NOT A `platform_settings` ROW ANY MORE, AND THE SCHEDULER IS WHY. This
     * used to read a row the panel edited, while `routes/console.php` and
     * `config/notifications.php` read `SESSIONS_TIMEZONE` — two sources for one
     * fact that agree until somebody saves the panel. The scheduler cannot be the
     * one to move: `routes/console.php` is loaded when `schedule:work` BOOTS and
     * by every artisan command, `migrate` on an empty database included, so a
     * cache or database read there takes the scheduler and a fresh deploy down
     * with the store. So everything reads the environment, and the panel shows
     * the value read-only. Moving the zone is a change to `SESSIONS_TIMEZONE` and
     * a restart of the workers and the scheduler.
     *
     * ⚠️ AND IT IS NOT THE ZONE A TIME IS SHOWN IN. A person reads their own
     * clock — {@see timezoneFor()} — because the product has users in Qatar and
     * in Egypt, and Egypt observes daylight saving.
     */
    public function timezone(): string
    {
        return UserClock::platformZone();
    }

    /** The zone a time is SHOWN to this person in — {@see UserClock::zoneFor()}. */
    public function timezoneFor(?User $user): string
    {
        return UserClock::zoneFor($user);
    }

    /** «2026-10-30 17:00 (توقيت مصر — القاهرة)» — {@see UserClock::format()}. */
    public function formatFor(?User $user, DateTimeInterface $at): string
    {
        return UserClock::format($user, $at);
    }

    public function graceMinutes(): int
    {
        return (int) PlatformSettings::get('sessions.grace_minutes', 5);
    }

    public function cancellationWindowMinutes(): int
    {
        return (int) PlatformSettings::get('sessions.cancellation_window_minutes', 1440);
    }

    /**
     * How long before a lesson its seat holders are reminded.
     *
     * ⚠️ A ROW, NOT A CONSTANT. It is an operational number an operator tunes
     * from the panel — sixty minutes is right for an evening class and useless
     * for one at seven in the morning — and a limit that can only change by
     * shipping code is a limit nobody ever tunes.
     */
    public function reminderLeadMinutes(): int
    {
        return (int) PlatformSettings::get('sessions.reminder_lead_minutes', 60);
    }

    public function joinWindowMinutes(): int
    {
        return (int) PlatformSettings::get('sessions.join_window_minutes', 15);
    }

    public function presenceIntervalSeconds(): int
    {
        return (int) PlatformSettings::get('sessions.presence_interval_seconds', 30);
    }

    /**
     * The most one ping may add to a stay.
     *
     * Twice the interval: one missed beat is tolerated, an hour of disconnection
     * is not credited as attendance when the browser comes back (FR-024).
     */
    public function maxPingCreditSeconds(): int
    {
        return $this->presenceIntervalSeconds() * 2;
    }

    public function attendanceEditWindowHours(): int
    {
        return (int) PlatformSettings::get('sessions.attendance_edit_window_hours', 48);
    }

    /**
     * The last moment a missed session can be made up (042), or null when there
     * was no lesson to miss.
     *
     * From the recording's FIRST publication; a session with a file and no
     * recording — and one published before the column existed — counts from its
     * end.
     */
    public function makeUpDeadline(ClassSession $session): ?CarbonInterface
    {
        if ($session->delivered_at === null) {
            return null;
        }

        return ($session->recording_published_at ?? $session->ends_at)->copy()
            ->addDays($this->makeUpDays());
    }

    public function makeUpDays(): int
    {
        return (int) PlatformSettings::get('sessions.make_up_days', 7);
    }

    public function reportDelayMinutes(): int
    {
        return (int) PlatformSettings::get('sessions.report_delay_minutes', 15);
    }

    public function recordingMaxAttempts(): int
    {
        return (int) config('sessions.recording_max_attempts', 5);
    }

    /** How many failed recordings in one window before the platform hears (019 FR-009ب). */
    public function recordingFailureAlertThreshold(): int
    {
        return (int) PlatformSettings::get('sessions.recording_failure_alert_threshold', 3);
    }

    public function recordingFailureAlertWindowHours(): int
    {
        return (int) PlatformSettings::get('sessions.recording_failure_alert_window_hours', 6);
    }

    /**
     * How long a join ticket is good for (017 FR-007).
     *
     * Short on purpose, and a setting rather than a constant: the ticket is the
     * whole door, and the library's own default is six hours.
     */
    public function ticketTtlMinutes(): int
    {
        return (int) PlatformSettings::get('sessions.ticket_ttl_minutes', 10);
    }

    /** How long a private-session request waits for an answer (023 · FR-023). */
    public function privateRequestTtlHours(): int
    {
        return (int) PlatformSettings::get('sessions.private_request_ttl_hours', 48);
    }

    /**
     * How far ahead a student must ask for a lesson — a private hour or a
     * rescheduled one. Read by both Actions and sent to the course page, so the
     * slots offered are the slots the server accepts.
     */
    public function minLeadMinutes(): int
    {
        return max(0, (int) PlatformSettings::get(
            'sessions.min_lead_minutes',
            (int) config('sessions.min_lead_minutes', 120),
        ));
    }

    /** How many requests one student may leave outstanding with one teacher (023 · FR-022أ). */
    public function privateRequestMaxPending(): int
    {
        return (int) PlatformSettings::get('sessions.private_request_max_pending', 3);
    }

    /**
     * The longest one freeze period may run, in days, counted inclusively.
     *
     * Read by `CreateFreezePeriod` and sent to the freeze screen, so the limit
     * shown is the limit the server enforces.
     */
    public function freezeMaxDays(): int
    {
        return max(1, (int) PlatformSettings::get(
            'sessions.freeze_max_days',
            (int) config('sessions.freeze_max_days', 30),
        ));
    }

    /** How many freeze periods may START in one platform-zone month, per scope. */
    public function freezeMaxPerMonth(): int
    {
        return max(1, (int) PlatformSettings::get(
            'sessions.freeze_max_per_month',
            (int) config('sessions.freeze_max_per_month', 2),
        ));
    }

    /** The room's ceiling, passed to the provider — never hard-coded (017 FR-003). */
    public function maxParticipants(): int
    {
        return (int) PlatformSettings::get('sessions.max_participants', 50);
    }

    /** How long after the start a seat with no ping becomes Absent (FR-021أ). */
    public function absenceThresholdSeconds(ClassSession $session): int
    {
        return $this->ratioOfDuration($session, 'sessions.absence_threshold_ratio', 0.5);
    }

    /** How long a student must stay to count as Present rather than Late. */
    public function requiredStaySeconds(ClassSession $session): int
    {
        return $this->ratioOfDuration($session, 'sessions.required_stay_ratio', 0.5);
    }

    /** How long the teacher must stay for the session to count as delivered. */
    public function teacherRequiredStaySeconds(ClassSession $session): int
    {
        return $this->ratioOfDuration($session, 'sessions.teacher_required_stay_ratio', 0.8);
    }

    private function ratioOfDuration(ClassSession $session, string $key, float $default): int
    {
        $ratio = (float) PlatformSettings::get($key, $default);

        return (int) round($session->duration_minutes * 60 * $ratio);
    }
}
