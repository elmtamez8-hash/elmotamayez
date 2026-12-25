<?php

declare(strict_types=1);

namespace App\Modules\LiveSessions\Support;

use App\Models\User;
use App\Modules\Courses\Models\Lesson;
use App\Modules\LiveSessions\Enums\AttendanceSource;
use App\Modules\LiveSessions\Enums\AttendanceStatus;
use App\Modules\LiveSessions\Enums\BookingStatus;
use App\Modules\LiveSessions\Enums\ClassSessionStatus;
use App\Modules\LiveSessions\Models\Attendance;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\LiveSessions\Models\SessionBooking;
use App\Modules\Tenancy\Support\Permissions;
use App\Shared\Contracts\SessionAttendanceDirectory;
use App\Shared\Data\MakeUpOffer;
use App\Shared\Support\TeacherSlice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * LiveSessions' answer to "did this person hold a seat?".
 *
 * Queries run without the workspace scope on purpose: a student books with many
 * teachers and asks to watch a recording before any workspace is current, so
 * scoping here would return nothing and silently deny every playback. The guard
 * is the student's own id, which is stricter than a workspace filter, not
 * looser — the same reasoning as EloquentEnrollmentDirectory.
 *
 * A late cancellation still counts. The seat was charged for (FR-010), so
 * withholding the recording would be taking payment and giving nothing.
 */
class EloquentSessionAttendanceDirectory implements SessionAttendanceDirectory
{
    private const ENTITLING = [BookingStatus::Booked, BookingStatus::CancelledLate];

    public function hasBookingForLesson(User $user, int $lessonId): bool
    {
        $sessionId = Lesson::query()
            ->withoutWorkspaceScope()
            ->whereKey($lessonId)
            ->value('class_session_id');

        if ($sessionId === null) {
            return false;
        }

        return SessionBooking::query()
            ->withoutWorkspaceScope()
            ->where('student_user_id', $user->getKey())
            ->where('class_session_id', $sessionId)
            ->whereIn('status', self::ENTITLING)
            ->exists();
    }

    public function hasSeatInSession(User $user, int $classSessionId): bool
    {
        /*
        | ⚠️ `occupiesSeat()` ONLY, WHICH IS NARROWER THAN `ENTITLING` ABOVE. A
        | late cancellation still entitles the RECORDING — the seat was charged
        | for — but it does not put the person in the room of a session they
        | pulled out of. Two questions, two predicates; sharing one constant is
        | how the second answer quietly becomes the first.
        */
        $statuses = [];

        foreach (BookingStatus::cases() as $status) {
            if ($status->occupiesSeat()) {
                $statuses[] = $status;
            }
        }

        return SessionBooking::query()
            ->withoutWorkspaceScope()
            ->where('student_user_id', $user->getKey())
            ->where('class_session_id', $classSessionId)
            ->whereIn('status', $statuses)
            ->exists();
    }

    public function hostsSession(User $user, int $classSessionId): bool
    {
        // ⚠️ THE PERMISSION FIRST, AND IT COSTS NOTHING: every student's post
        // into a session room asks this, and a student stops here before the
        // session row is read at all.
        if (! $user->can(Permissions::SESSIONS_HOST)) {
            return false;
        }

        $session = ClassSession::query()->withoutWorkspaceScope()->find($classSessionId);

        // The very ability `BroadcastController` gates the host routes on.
        return $session !== null && Gate::forUser($user)->allows('host', $session);
    }

    public function makeUpFor(User $user, int $classSessionId): ?MakeUpOffer
    {
        $row = Attendance::query()
            ->withoutWorkspaceScope()
            ->where('class_session_id', $classSessionId)
            ->where('student_user_id', $user->getKey());

        $mark = (clone $row)->first();

        if ($mark === null) {
            return null;
        }

        if ($mark->wasMadeUp()) {
            return new MakeUpOffer(counted: true);
        }

        $session = ClassSession::query()->withoutWorkspaceScope()->find($classSessionId);
        $deadline = $session === null ? null : app(SessionSettings::class)->makeUpDeadline($session);

        if ($session === null || $deadline === null || $deadline->isPast() || ! $row->canBeMadeUp($session)->exists()) {
            return null;
        }

        return new MakeUpOffer(counted: false, deadlineAt: $deadline);
    }

    public function wasRemovedFromSession(User $user, int $classSessionId): bool
    {
        // `withoutWorkspaceScope()` for the reason every reader on this path
        // needs it, and this one is asked from BOTH sides: a student is a member
        // of no workspace so the context is null, and the teacher's own request
        // would AND the wrong workspace and find nothing. Same spelling as
        // `RoomRevocation::wasRemoved()`, which is the door this mirrors. (It
        // lived on `IssueJoinTicket` until the heartbeat split moved it,
        // 2026-09-15.)
        return Attendance::query()
            ->withoutWorkspaceScope()
            ->where('class_session_id', $classSessionId)
            ->where('student_user_id', $user->getKey())
            ->whereNotNull('removed_at')
            ->exists();
    }

    /**
     * ⚠️ THE HOST IS EXCLUDED, and without that the teacher earns attendance
     * points for every lesson they teach and tops their own students' board for
     * ever. The host's attendance row exists on purpose — CloseClassSession
     * judges delivery from it — so the exclusion has to happen at the read.
     *
     * `Attendance::scopeExcludingHost()` rather than a fourth hand-written
     * `where('student_user_id', '!=', ...)`: the class register and the session
     * report already read the same rule, and one rule written in three places is
     * how the third place gets it wrong.
     *
     * @return list<int>
     */
    public function attendeeUserIds(int $classSessionId): array
    {
        $session = ClassSession::query()
            ->withoutWorkspaceScope()
            ->with('teacherProfile:id,user_id')
            ->find($classSessionId);

        if ($session === null) {
            return [];
        }

        $rows = Attendance::query()
            ->withoutWorkspaceScope()
            ->where('class_session_id', $classSessionId)
            ->where('status', '!=', AttendanceStatus::Absent->value)
            // Points follow the room, never the recording (042 · FR-019).
            ->whereIn('source', AttendanceSource::inPersonValues())
            ->excludingHost($session)
            ->pluck('student_user_id');

        $ids = [];

        foreach ($rows as $id) {
            $ids[] = (int) $id;
        }

        return $ids;
    }

    /**
     * ⚠️ THE ATTENDANCE TABLE, NOT THE BOOKINGS ONE — see the contract. Only
     * `absent` fails: present, late and excused all count, the last because an
     * excusal is the teacher's decision that the absence is not held against
     * the student.
     *
     * @param  list<int>  $classSessionIds
     * @return list<int>
     */
    public function attendedSessionIds(User $user, array $classSessionIds): array
    {
        if ($classSessionIds === []) {
            return [];
        }

        $rows = Attendance::query()
            ->withoutWorkspaceScope()
            ->where('student_user_id', $user->getKey())
            ->whereIn('class_session_id', $classSessionIds)
            ->where('status', '!=', AttendanceStatus::Absent->value)
            ->pluck('class_session_id');

        $ids = [];

        foreach ($rows as $id) {
            $ids[] = (int) $id;
        }

        return $ids;
    }

    /**
     * ⚠️ `DISTINCT` ON THE SESSION, NOT A ROW COUNT. The unique index on
     * `attendances` makes one row per student per session today, so the two
     * numbers agree — and a count that relies on an index it does not name is one
     * schema change away from letting a student rate a teacher they met once.
     *
     * Excused counts, only `absent` fails — the rule written three times in the
     * contract this implements.
     */
    public function attendedSessionCountInWorkspace(User $user, int $workspaceId): int
    {
        return Attendance::query()
            ->withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->where('student_user_id', $user->getKey())
            ->where('status', '!=', AttendanceStatus::Absent->value)
            // Rating a teacher takes lessons sat with them (042 · FR-020).
            ->whereIn('source', AttendanceSource::inPersonValues())
            ->distinct()
            ->count('class_session_id');
    }

    /**
     * ⚠️ CANCELLED AND SUSPENDED SESSIONS ARE SKIPPED, NOT TREATED AS THE
     * PREVIOUS ONE. Nobody could attend a class that did not happen, so gating
     * on it would shut the rest of the course behind it — and a freeze, which
     * exists to protect the student, would become the thing that locks them out.
     *
     * @param  list<int>  $classSessionIds
     * @return array<int, int|null>
     */
    /**
     * ٠٢٦ — أيُّ هذه الحصصِ انتهى أمرُها، فصارَ لمحتواها وجود؟
     *
     * ⚠️ `withoutWorkspaceScope()` FOR THE REASON EVERY READ IN THIS CLASS
     * CARRIES IT, and here it decides whether a row is SHOWN AT ALL: the caller
     * is a student, whose context resolves to whatever `users.last_workspace_id`
     * holds — null for most of them, and somebody else's teacher for the six a
     * seeder or an invitation ever stamped. A scoped read answers "not released"
     * for those, which on this path means "hide the row", silently.
     *
     * @param  list<int>  $classSessionIds
     * @return list<int>
     */
    public function releasedSessionIds(array $classSessionIds): array
    {
        if ($classSessionIds === []) {
            return [];
        }

        $ids = [];

        foreach (ClassSession::query()
            ->withoutWorkspaceScope()
            ->whereIn('id', $classSessionIds)
            ->where(fn ($query) => $query
                ->whereNotNull('delivered_at')
                ->orWhere('status', ClassSessionStatus::Cancelled->value))
            ->pluck('id') as $id) {
            $ids[] = (int) $id;
        }

        return $ids;
    }

    public function releaseStatesFor(array $classSessionIds): array
    {
        if ($classSessionIds === []) {
            return [];
        }

        $states = [];

        foreach (ClassSession::query()
            ->withoutWorkspaceScope()
            ->whereIn('id', $classSessionIds)
            ->where(fn ($query) => $query
                ->whereNotNull('delivered_at')
                ->orWhere('status', ClassSessionStatus::Cancelled->value))
            ->get(['id', 'delivered_at']) as $session) {
            $states[(int) $session->getKey()] = $session->delivered_at !== null;
        }

        return $states;
    }

    /**
     * ⚠️ ONE STATEMENT FOR BOTH ARMS, and `orWhereExists` rather than two
     * queries merged in PHP: this is asked once per curriculum tree, beside a
     * budget test that fails on a query added to that path.
     *
     * ⚠️ AND THE ATTENDANCE ARM IS A SUBQUERY ON ITS OWN TABLE, not a join — a
     * student with a booking AND an attendance row would otherwise come back
     * twice and the caller would flip a duplicate key for nothing.
     */
    public function paidSessionIdsFor(User $user, array $classSessionIds): array
    {
        if ($classSessionIds === []) {
            return [];
        }

        $entitling = array_map(
            static fn (BookingStatus $status): string => $status->value,
            self::ENTITLING,
        );

        $ids = [];

        foreach (ClassSession::query()
            ->withoutWorkspaceScope()
            ->whereIn('id', $classSessionIds)
            ->where(fn ($query) => $query
                ->whereExists(fn ($sub) => $sub->selectRaw('1')
                    ->from('session_bookings')
                    ->whereColumn('session_bookings.class_session_id', 'class_sessions.id')
                    ->where('session_bookings.student_user_id', $user->getKey())
                    ->whereIn('session_bookings.status', $entitling))
                ->orWhereExists(fn ($sub) => $sub->selectRaw('1')
                    ->from('attendances')
                    ->whereColumn('attendances.class_session_id', 'class_sessions.id')
                    ->where('attendances.student_user_id', $user->getKey())
                    ->where('attendances.status', '!=', AttendanceStatus::Absent->value)
                    // A make-up opens nothing that was shut (042 · FR-018).
                    ->whereIn('attendances.source', AttendanceSource::inPersonValues())))
            ->pluck('id') as $id) {
            $ids[] = (int) $id;
        }

        return $ids;
    }

    public function previousCountableSessionIds(array $classSessionIds): array
    {
        if ($classSessionIds === []) {
            return [];
        }

        $targets = ClassSession::query()
            ->withoutWorkspaceScope()
            ->whereIn('id', $classSessionIds)
            ->get(['id', 'workspace_id', 'course_id', 'cohort_id', 'starts_at']);

        $out = [];

        foreach ($targets as $target) {
            $out[(int) $target->getKey()] = null;
        }

        if ($targets->isEmpty()) {
            return $out;
        }

        /*
         | One query for the whole candidate pool rather than one per target:
         | the timetable asks about twenty sessions at once, and the index
         | `(workspace_id, course_id, cohort_id, starts_at)` is what makes this
         | cheap. Candidates are every countable session of the courses involved
         | that started before the latest target.
         |
         | ⚠️ AND «THE PREVIOUS SESSION» IS THE PREVIOUS ONE IN THE STUDENT'S OWN
         | GROUP (FR-025أ). Two groups meeting on different days meant the
         | Sunday student's «previous» could be Saturday's class — a booking
         | refused over a session they were never in, whose reason CANNOT EVEN BE
         | SHOWN to them, because that session is hidden from their timetable by
         | FR-025. A refusal with no action behind it and no readable cause.
         */
        $candidates = ClassSession::query()
            ->withoutWorkspaceScope()
            ->whereIn('workspace_id', $targets->pluck('workspace_id')->unique()->all())
            ->whereIn('course_id', $targets->pluck('course_id')->filter()->unique()->all())
            ->whereIn('status', [ClassSessionStatus::Completed->value, ClassSessionStatus::Live->value, ClassSessionStatus::Interrupted->value])
            ->where('starts_at', '<', $targets->max('starts_at'))
            ->orderByDesc('starts_at')
            ->get(['id', 'workspace_id', 'course_id', 'cohort_id', 'starts_at']);

        foreach ($targets as $target) {
            if ($target->course_id === null) {
                continue;
            }

            $previous = $candidates->first(
                /*
                 | ⚠️ THE COHORT IS COMPARED WITH NULLS INTACT, never through a
                 | cast. `(int) null === 0`, so casting both sides makes every
                 | unassigned session match every other unassigned session AND
                 | any group whose id happened to be zero — and, worse, it makes
                 | an assigned session in a course with no groups indistinguishable
                 | from one that has them. A session with no group matches a
                 | session with no group, and nothing else.
                 */
                fn (ClassSession $candidate): bool => (int) $candidate->workspace_id === (int) $target->workspace_id
                    && (int) $candidate->course_id === (int) $target->course_id
                    && self::sameCohort($candidate->cohort_id, $target->cohort_id)
                    && $candidate->starts_at < $target->starts_at,
            );

            $out[(int) $target->getKey()] = $previous === null ? null : (int) $previous->getKey();
        }

        return $out;
    }

    /** @return list<int> */
    public function bookedLessonIdsFor(User $user): array
    {
        $sessionIds = SessionBooking::query()
            ->withoutWorkspaceScope()
            ->where('student_user_id', $user->getKey())
            ->whereIn('status', self::ENTITLING)
            ->pluck('class_session_id');

        $ids = Lesson::query()
            ->withoutWorkspaceScope()
            ->whereIn('class_session_id', $sessionIds)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        return array_values($ids);
    }

    public function attendanceShareInPeriod(
        User $student,
        int $workspaceId,
        CarbonImmutable $from,
        CarbonImmutable $to,
        ?TeacherSlice $slice = null,
    ): ?float {
        /*
        | ⚠️ THE UPPER BOUND IS THE START OF THE NEXT DAY. `starts_at` is a
        | timestamp and the period bounds are DATES, so `<= period_end` binds
        | midnight and drops every class held on the last day of the term — the
        | boundary that already cost `FreezePeriod::covering()` its own fix.
        */
        $sessionIds = ClassSession::query()
            ->withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->where('status', ClassSessionStatus::Completed)
            ->where('starts_at', '>=', $from->startOfDay())
            ->where('starts_at', '<', $to->startOfDay()->addDay())
            ->when($slice !== null, fn ($query) => $query->where(fn ($mine) => $mine
                ->whereIn('course_id', $slice->courseIds ?? [])
                // A private hour names no course: it counts for the calendar it was
                // taught on, and only for a student who was in it.
                ->orWhere(fn ($hour) => $hour
                    ->whereNull('course_id')
                    ->where(fn ($calendar) => $calendar
                        ->whereIn('teacher_profile_id', DB::table('teacher_profiles')->select('id')->where('user_id', $slice?->teacherId))
                        ->when($slice?->isOwner === true, fn ($owner) => $owner->orWhereNull('teacher_profile_id')))
                    ->whereExists(fn ($row) => $row->from('attendances')
                        ->whereColumn('attendances.class_session_id', 'class_sessions.id')
                        ->where('attendances.student_user_id', $student->getKey())))))
            ->pluck('id');

        // No class was held. Null rather than zero: a term with no sessions is
        // not a term the student missed, and the caller drops the component and
        // re-weights the rest instead of grading them on a class nobody taught.
        if ($sessionIds->isEmpty()) {
            return null;
        }

        $attended = Attendance::query()
            ->withoutWorkspaceScope()
            ->whereIn('class_session_id', $sessionIds)
            ->where('student_user_id', $student->getKey())
            ->where('status', '!=', AttendanceStatus::Absent->value)
            ->distinct()
            ->count('class_session_id');

        return round($attended / $sessionIds->count() * 100, 2);
    }

    /** @return list<int> */
    public function seatHolderUserIds(int $classSessionId, int $workspaceId, int $afterUserId = 0, ?int $limit = null): array
    {
        // `occupiesSeat()` rather than `ENTITLING`, the same narrower predicate
        // `hasSeatInSession()` uses: a late cancellation still entitles the
        // recording it was charged for, but the person is not coming and a
        // notice about the room is not addressed to them.
        $statuses = [];

        foreach (BookingStatus::cases() as $status) {
            if ($status->occupiesSeat()) {
                $statuses[] = $status;
            }
        }

        // The second lock on the same door, asked first and asked plainly. The
        // caller resolved this session from a uuid inside their own workspace;
        // this refuses to answer about anybody else's even if that resolution is
        // ever loosened. An empty list rather than an exception: the question
        // «who holds a seat in a session that is not yours» has an answer, and
        // it is nobody.
        $belongs = ClassSession::query()
            ->withoutWorkspaceScope()
            ->whereKey($classSessionId)
            ->where('workspace_id', $workspaceId)
            ->exists();

        if (! $belongs) {
            return [];
        }

        /** @var list<int> $ids */
        $ids = SessionBooking::query()
            ->withoutWorkspaceScope()
            ->where('class_session_id', $classSessionId)
            ->whereIn('status', $statuses)
            ->when($afterUserId > 0, fn (Builder $page) => $page->where('student_user_id', '>', $afterUserId))
            ->distinct()
            ->orderBy('student_user_id')
            ->when($limit !== null, fn (Builder $page) => $page->limit((int) $limit))
            ->pluck('student_user_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        return $ids;
    }

    /** Null matches null; anything else matches by value. */
    private static function sameCohort(mixed $left, mixed $right): bool
    {
        if ($left === null || $right === null) {
            return $left === null && $right === null;
        }

        return (int) $left === (int) $right;
    }
}
