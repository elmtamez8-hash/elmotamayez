<?php

declare(strict_types=1);

namespace App\Modules\LiveSessions\Models;

use App\Models\BaseModel;
use App\Models\User;
use App\Modules\LiveSessions\Enums\AttendanceSource;
use App\Modules\LiveSessions\Enums\AttendanceStatus;
use App\Shared\Traits\BelongsToWorkspace;
use App\Shared\Traits\HasUuid;
use Carbon\CarbonInterface;
use Database\Factories\Modules\LiveSessions\AttendanceFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One student's standing in one session.
 *
 * A bridge row. Reading it is guarded three ways: the student owns theirs, a
 * guardian sees their own child's and nobody else's (FR-023ب), and a teacher
 * sees only sessions in their own workspace (NFR-001أ).
 *
 * `auto_status` is kept alongside `status` on purpose: an override must never
 * erase what the system worked out (FR-025). A register that hides having been
 * edited is trusted more than it has earned.
 *
 * @property AttendanceStatus $status
 * @property AttendanceStatus|null $auto_status
 * @property AttendanceSource $source
 * @property CarbonInterface|null $first_joined_at
 * @property CarbonInterface|null $last_ping_at
 * @property CarbonInterface|null $confirmed_at
 * @property CarbonInterface|null $report_sent_at
 * @property CarbonInterface|null $recording_watched_at
 * @property CarbonInterface|null $made_up_at when the recording or the file lifted an absence (spec 042)
 * @property CarbonInterface|null $removed_at
 * @property CarbonInterface|null $broadcast_seen_at the provider itself saw this HOST in the room; not fillable
 * @property CarbonInterface|null $mic_locked_at the host muted this student (`RoomMediaRights`)
 * @property CarbonInterface|null $mic_allowed_at the host let this student speak while the room is locked
 * @property CarbonInterface|null $screen_share_allowed_at the host let this student share a screen
 * @property CarbonInterface|null $overridden_at
 * @property CarbonInterface|null $credit_verdict_at stamped ⇒ THIS SEAT WAS
 *                                                   CHARGED, which is not the same as «the stay reached the
 *                                                   bar»: FR-008ج charges the silent no-show too, and the four
 *                                                   exemptions (excused · removed · notified · never
 *                                                   delivered) are judged in `CloseClassSession` and frozen
 *                                                   here. It is read as «charged» by the billing side and as
 *                                                   «receives the hour» by the content gate, because those are
 *                                                   one set. Null on a JUDGED session means exempt; the
 *                                                   «not judged yet» branch is `class_sessions.attended_seats
 *                                                   IS NULL`, read from the SESSION.
 */
class Attendance extends BaseModel
{
    /** @use HasFactory<AttendanceFactory> */
    use BelongsToWorkspace, HasFactory, HasUuid;

    protected $fillable = [
        'workspace_id',
        'class_session_id',
        'student_user_id',
        'status',
        'source',
        'first_joined_at',
        'last_ping_at',
        // ⚠️ `stay_seconds` IS DELIBERATELY ABSENT SINCE ٠٣٥, and removing the
        // `->default(0)` from its migration is what would break three callers.
        // Measured: `RecordPresencePing.php:70`, `CloseClassSession.php:129`
        // and `MarkAbsenteesJob.php:75` all pass `'stay_seconds' => 0` inside a
        // `firstOrCreate` attributes array — i.e. through mass assignment,
        // which now discards the key in silence and lands on the column
        // default. They survive BECAUSE of that default.
        //
        // It is out because the column became MONEY with ٠٣٥: the seat is
        // charged when the stay reaches the bar, so any bulk update written
        // tomorrow is a teacher writing a deduction against their own student.
        // Every legitimate writer uses `forceFill()` and the arithmetic in
        // `RecordPresencePing`, which is the one spelling of it.
        'auto_status',
        'overridden_by',
        'overridden_at',
        'override_reason',
        'confirmed_at',
        'removed_at',
        // The host's media decisions about this seat (2026-09-30) — written only
        // by `PerformHostAction`, read by the ticket.
        'mic_locked_at',
        'mic_allowed_at',
        'screen_share_allowed_at',
        'report_sent_at',
        'recording_watched_at',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'status' => AttendanceStatus::class,
            'auto_status' => AttendanceStatus::class,
            'source' => AttendanceSource::class,
            'first_joined_at' => 'datetime',
            'last_ping_at' => 'datetime',
            'stay_seconds' => 'integer',
            'overridden_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'removed_at' => 'datetime',
            'broadcast_seen_at' => 'datetime',
            'mic_locked_at' => 'datetime',
            'mic_allowed_at' => 'datetime',
            'screen_share_allowed_at' => 'datetime',
            // ٠٣٥ — written inside the close loop's existing `forceFill`, and
            // deliberately not fillable for the reason `stay_seconds` left.
            'credit_verdict_at' => 'datetime',
            'report_sent_at' => 'datetime',
            // Claimed by a conditional UPDATE in `SendAbsenceAlerts`, never
            // mass-assigned — the `captured_order_id` rule.
            'absence_alerted_at' => 'datetime',
            'recording_watched_at' => 'datetime',
            // Spec 042 — written by the make-up's conditional UPDATE alone.
            'made_up_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ClassSession, $this> */
    public function classSession(): BelongsTo
    {
        return $this->belongsTo(ClassSession::class);
    }

    /** @return BelongsTo<User, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_user_id');
    }

    /**
     * The one definition of «an absence the recording or the file may lift»
     * (042). The writer puts it in its UPDATE and the student's notice asks it,
     * so the screen cannot promise what the write refuses.
     *
     * The system's own «غائب» only: a person's mark, an excuse, an ejection and
     * staff in the room are none of its business.
     *
     * @param  Builder<Attendance>  $query
     */
    public function scopeCanBeMadeUp(Builder $query, ClassSession $session): void
    {
        $query->where('status', AttendanceStatus::Absent->value)
            ->where('source', AttendanceSource::Automatic->value)
            ->whereNull('overridden_at')
            ->whereNull('removed_at');

        $this->scopeExcludingHost($query, $session);
    }

    /** Present because of the recording or the file, not because they were there. */
    public function wasMadeUp(): bool
    {
        return $this->status === AttendanceStatus::Present && $this->source->isMadeUp();
    }

    /**
     * The mark as a person reads it: «حاضر — شاهد التسجيل», never a bare «حاضر»
     * for somebody who was not in the lesson (042 · FR-012). Every screen and
     * message that names a mark reads it here.
     */
    public function statusLabel(): string
    {
        return $this->wasMadeUp()
            ? $this->status->label().' — '.$this->source->label()
            : $this->status->label();
    }

    public function wasOverridden(): bool
    {
        return $this->overridden_at !== null;
    }

    /**
     * The register, without the person teaching it.
     *
     * ⚠️ THE HOST HAS A ROW HERE ON PURPOSE, AND IT IS NOT A STUDENT ROW.
     *
     * `CloseClassSession` judges delivery — the teacher's pay — from the host's
     * own attendance row, so the heartbeat records them like anyone else and
     * removing that row would stop every session from being billable. What must
     * not happen is showing it as a line in the class roll: on 2026-08-18 the
     * first real session put «Demo Teacher» in the teacher's own register,
     * marked absent, beside a manual-attendance control and a note field
     * labelled «تصل وليّ الأمر مع تقرير الحصة».
     *
     * `SendSessionReportsJob` already knew this and skipped the row in a loop.
     * One rule in two places is how the third caller gets it wrong, so it lives
     * here now and both read it.
     *
     * ⚠️ AND «THE HOST» IS EVERY MEMBER OF STAFF IN THE ROOM, NOT ONLY THE
     * SESSION'S OWN TEACHER (2026-09-26). An assistant holding `sessions.host`
     * joins with no seat, and the heartbeat writes them a row exactly as it does
     * the teacher. Excluding the teacher's id alone left that row in: the
     * assistant stood in the class register, collected attendance points through
     * `attendeeUserIds()`, and counted as a student the teacher had taught. So
     * the scope now also keeps only people with a booking on this session —
     * `seatHoldersOnly()` — which is the one way a non-host gets into a room
     * (`RoomRevocation::stillAdmitted()`), and the same «booked ⇒ student, else
     * staff» line `ReadSessionRoster::roleFor()` draws.
     *
     * The rows themselves stay: `ReadSessionRoster` names the assistant from
     * theirs, and `CloseClassSession::wasDelivered()` reads the teacher's by id.
     * The teacher's `!=` stays too — it costs nothing and does not depend on the
     * teacher never having booked their own lesson.
     *
     * @param  Builder<Attendance>  $query
     */
    public function scopeExcludingHost(Builder $query, ClassSession $session): void
    {
        $hostUserId = $session->teacherProfile?->user_id;

        // A session with no teacher profile has no host to exclude — filtering
        // on null would empty the register instead of leaving it whole.
        if ($hostUserId !== null) {
            $query->where('student_user_id', '!=', $hostUserId);
        }

        $this->scopeSeatHoldersOnly($query);
    }

    /**
     * Only rows whose person holds a booking on the row's own session — in any
     * status, because the register lists a late canceller and an excused seat
     * too; what it must never list is somebody who got in without a seat, which
     * only staff can.
     *
     * CORRELATED on both columns, so it works across many sessions at once
     * (`SyncTeacherCountersJob`) as well as one, and it is a subquery rather than
     * a second statement — the unique `(class_session_id, student_user_id)` index
     * on `session_bookings` answers it.
     *
     * @param  Builder<Attendance>  $query
     */
    public function scopeSeatHoldersOnly(Builder $query): void
    {
        $query->whereExists(fn ($sub) => $sub->selectRaw('1')
            ->from('session_bookings')
            ->whereColumn('session_bookings.class_session_id', 'attendances.class_session_id')
            ->whereColumn('session_bookings.student_user_id', 'attendances.student_user_id'));
    }
}
