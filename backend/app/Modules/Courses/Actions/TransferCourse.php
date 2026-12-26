<?php

declare(strict_types=1);

namespace App\Modules\Courses\Actions;

use App\Models\User;
use App\Modules\Courses\Events\CourseTransferred;
use App\Modules\Courses\Exceptions\CourseHasLiveWork;
use App\Modules\Courses\Models\Course;
use App\Modules\Courses\Support\CourseTeacherProfile;
use App\Modules\LiveSessions\Enums\ClassSessionStatus;
use App\Modules\LiveSessions\Models\PrivateSessionRequest;
use App\Modules\Marketplace\Support\MarketplaceCache;
use App\Modules\Tenancy\Support\TeachingMembers;
use App\Shared\Actions\Action;
use App\Shared\Contracts\AssistantScopeDirectory;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Spec 043 — the owner hands a course to another teacher of the academy, with
 * everything filed under it, the lessons ahead included. Pay for delivered sessions stays where it is: it is
 * recorded per session, never read from the course.
 *
 * An assistant's scope rows on the course are KEPT. The directory intersects them
 * with their teacher's own courses, so they reach nothing — while deleting an
 * assistant's last row would open every course of their teacher to them.
 */
class TransferCourse extends Action
{
    public function __construct(private readonly AssistantScopeDirectory $directory) {}

    public function handle(User $actor, Course $course, string $teacherUuid): Course
    {
        $workspaceId = (int) $course->workspace_id;
        $from = $course->teacher_user_id;
        $to = TeachingMembers::query($workspaceId)->where('uuid', $teacherUuid)->value('id');

        if ($to === null) {
            throw ValidationException::withMessages(['teacher' => 'هذا المدرّس ليس ضمن فريقك. حدّث الصفحة واختر من جديد.']);
        }

        if ($from !== null && (int) $to === (int) $from) {
            throw ValidationException::withMessages(['teacher' => 'الكورس مع هذا المدرّس بالفعل.']);
        }

        // Read out here: inside, it would fix MySQL's snapshot before the locks.
        $pricedBy = CourseTeacherProfile::resolve($workspaceId, (int) $to);

        [$sessions, $requests] = DB::transaction(function () use ($actor, $course, $workspaceId, $from, $to, $pricedBy): array {
            // The claim FIRST: of two owners at once, one row change wins.
            $claimed = DB::table('courses')
                ->where('id', $course->getKey())
                ->where(fn ($query) => $from === null ? $query->whereNull('teacher_user_id') : $query->where('teacher_user_id', $from))
                ->update([
                    'teacher_user_id' => (int) $to,
                    'teacher_profile_id' => $pricedBy,
                    'updated_at' => now(),
                ]);

            abort_if($claimed !== 1, 409, 'نُقل الكورس قبل لحظات من جهة أخرى. حدّث الصفحة.');

            // Both calendars: a session being scheduled right now claims the same
            // version (`SessionClash::assertFree()`), so none slips past the move.
            DB::table('teacher_profiles')
                ->where('workspace_id', $workspaceId)
                ->where(fn ($query) => $query->whereIn('user_id', [$from ?? 0, (int) $to])->orWhere('id', $course->teacher_profile_id))
                ->update(['schedule_version' => DB::raw('schedule_version + 1')]);

            $moved = $this->moveWaitingWork($course, $workspaceId, $from === null ? null : (int) $from, (int) $to);

            activity()
                ->performedOn($course)
                ->causedBy($actor)
                ->withProperties(['workspace_id' => $workspaceId, 'from_user_id' => $from, 'to_user_id' => (int) $to])
                ->log('course.transferred');

            return $moved;
        });

        $this->directory->forgetWorkspace($workspaceId);
        MarketplaceCache::flush();

        // Written past the model, so the search index is told by hand.
        $course->refresh()->searchable();

        CourseTransferred::dispatch((int) $course->getKey(), $workspaceId, (int) $to, (int) $actor->getKey(), $sessions, $requests);

        return $course;
    }

    /**
     * The lessons still ahead and the unanswered private requests follow the
     * course (owner decision 2026-12-26). Pay is settled at
     * delivery: the lower of the two teachers' rates (`AccrueTeachingUnits::rateFor()`). A session somebody ELSE holds on
     * this course is not the outgoing teacher's to give, and stays.
     *
     * ⛔ Inside the transaction and after both calendars are locked, so on MySQL
     * these are its first plain reads and see whatever was scheduled just before.
     *
     * @return array{int, int} how many lessons and requests moved
     */
    private function moveWaitingWork(Course $course, int $workspaceId, ?int $from, int $to): array
    {
        $unfinished = fn (): Builder => DB::table('class_sessions as s')
            ->where('s.course_id', $course->getKey())
            ->whereNotIn('s.status', [ClassSessionStatus::Completed->value, ClassSessionStatus::Cancelled->value])
            ->where('s.ends_at', '>', now());

        $this->refuse('توجد حصة تعمل الآن في هذا الكورس. انقله بعد انتهائها.', $unfinished()->where(fn ($query) => $query
            ->where('s.starts_at', '<=', now())
            ->orWhereIn('s.status', [ClassSessionStatus::Live->value, ClassSessionStatus::Interrupted->value])));

        $outgoing = $this->outgoingProfiles($course, $workspaceId, $from);
        $sessions = $unfinished()->whereIn('s.teacher_profile_id', $outgoing);
        $requests = DB::table('private_session_requests')
            ->where('course_id', $course->getKey())
            ->whereIn('teacher_profile_id', $outgoing)
            ->where('status', PrivateSessionRequest::PENDING)
            ->where('expires_at', '>', now());

        if ((clone $sessions)->doesntExist() && (clone $requests)->doesntExist()) {
            return [0, 0];
        }

        // Their OWN profile: `CourseTeacherProfile` falls back to the owner's for
        // pricing, and that would put these lessons on the owner's calendar.
        $profile = DB::table('teacher_profiles')->where('workspace_id', $workspaceId)->where('user_id', $to)->value('id');

        if ($profile === null) {
            throw ValidationException::withMessages(['teacher' => 'لم يُكمل هذا المدرّس ملفّه بعد، فلا يمكن نقل حصص الكورس القادمة إليه.']);
        }

        // Half-open, as `SessionClash` asks it. A frozen lesson holds no hour.
        $this->refuse('للمدرّس الجديد حصص أخرى في مواعيد حصص هذا الكورس. غيّر الموعد أو ألغِ إحداهما ثم أعد النقل.', (clone $sessions)
            ->where('s.status', '!=', ClassSessionStatus::Suspended->value)
            ->whereExists(fn (Builder $busy) => $busy->from('class_sessions as other')
                ->where('other.teacher_profile_id', $profile)
                ->whereNotIn('other.status', [ClassSessionStatus::Cancelled->value, ClassSessionStatus::Suspended->value])
                ->whereColumn('other.starts_at', '<', 's.ends_at')
                ->whereColumn('other.ends_at', '>', 's.starts_at')));

        // By id: an UPDATE through an alias is spelled differently per database.
        $movedSessions = DB::table('class_sessions')
            ->whereIn('id', (clone $sessions)->pluck('s.id')->all())
            ->update([
                // The FIRST teacher, across two transfers: settlement pays the lower rate.
                // Written before `teacher_profile_id`: MySQL reads the new value after it.
                'transferred_from_profile_id' => DB::raw('COALESCE(transferred_from_profile_id, teacher_profile_id)'),
                'teacher_profile_id' => $profile,
                'updated_at' => now(),
            ]);

        return [$movedSessions, $requests->update(['teacher_profile_id' => $profile, 'updated_at' => now()])];
    }

    /** @return list<int> the profile(s) the outgoing teacher schedules this course under */
    private function outgoingProfiles(Course $course, int $workspaceId, ?int $from): array
    {
        return array_values(DB::table('teacher_profiles')
            ->where('workspace_id', $workspaceId)
            ->where(fn ($query) => $query->where('user_id', $from)->orWhere('id', $course->teacher_profile_id))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all());
    }

    private function refuse(string $why, Builder $sessions): void
    {
        $count = (clone $sessions)->count();

        if ($count === 0) {
            return;
        }

        throw new CourseHasLiveWork($why, array_values($sessions->orderBy('s.starts_at')->limit(5)
            ->get(['s.uuid', 's.title', 's.starts_at'])
            ->map(fn (object $row): array => [
                'uuid' => (string) $row->uuid,
                'title' => (string) $row->title,
                'starts_at' => Carbon::parse($row->starts_at)->toIso8601String(),
            ])->all()), $count);
    }
}
