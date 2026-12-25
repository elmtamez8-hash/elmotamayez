<?php

declare(strict_types=1);

namespace App\Modules\Courses\Actions;

use App\Models\User;
use App\Modules\Courses\Exceptions\CourseHasLiveWork;
use App\Modules\Courses\Models\Course;
use App\Modules\Courses\Support\CourseTeacherProfile;
use App\Modules\LiveSessions\Enums\ClassSessionStatus;
use App\Modules\LiveSessions\Models\PrivateSessionRequest;
use App\Modules\Marketplace\Support\MarketplaceCache;
use App\Modules\Tenancy\Support\TeachingMembers;
use App\Shared\Actions\Action;
use App\Shared\Contracts\AssistantScopeDirectory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Spec 043 — the owner hands a course to another teacher of the academy, with
 * everything filed under it. Pay for delivered sessions stays where it is: it is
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

        DB::transaction(function () use ($actor, $course, $workspaceId, $from, $to): void {
            // The claim FIRST: of two owners at once, one row change wins.
            $claimed = DB::table('courses')
                ->where('id', $course->getKey())
                ->where(fn ($query) => $from === null ? $query->whereNull('teacher_user_id') : $query->where('teacher_user_id', $from))
                ->update([
                    'teacher_user_id' => (int) $to,
                    'teacher_profile_id' => CourseTeacherProfile::resolve($workspaceId, (int) $to),
                    'updated_at' => now(),
                ]);

            abort_if($claimed !== 1, 409, 'نُقل الكورس قبل لحظات من جهة أخرى. حدّث الصفحة.');

            // A session being scheduled right now claims this same version
            // (`SessionClash::assertFree()`), so it cannot slip past the check below.
            DB::table('teacher_profiles')
                ->where('workspace_id', $workspaceId)
                ->where(fn ($query) => $query->where('user_id', $from)->orWhere('id', $course->teacher_profile_id))
                ->update(['schedule_version' => DB::raw('schedule_version + 1')]);

            $this->refuseLiveWork($course);

            activity()
                ->performedOn($course)
                ->causedBy($actor)
                ->withProperties(['workspace_id' => $workspaceId, 'from_user_id' => $from, 'to_user_id' => (int) $to])
                ->log('course.transferred');
        });

        $this->directory->forgetWorkspace($workspaceId);
        MarketplaceCache::flush();

        // Written past the model, so the search index is told by hand.
        $course->refresh()->searchable();

        return $course;
    }

    private function refuseLiveWork(Course $course): void
    {
        // A lesson in progress counts. A reschedule request hangs off a session
        // that is itself still ahead, so the session already names it.
        $sessions = DB::table('class_sessions')
            ->where('course_id', $course->getKey())
            ->whereNotIn('status', [ClassSessionStatus::Completed->value, ClassSessionStatus::Cancelled->value])
            ->where('ends_at', '>', now());
        $count = (clone $sessions)->count();

        $requests = DB::table('private_session_requests')
            ->where('course_id', $course->getKey())
            ->where('status', PrivateSessionRequest::PENDING)
            ->where('expires_at', '>', now())
            ->count();

        if ($count === 0 && $requests === 0) {
            return;
        }

        throw new CourseHasLiveWork(
            array_values($sessions->orderBy('starts_at')->limit(5)->get(['uuid', 'title', 'starts_at'])
                ->map(fn (object $row): array => [
                    'uuid' => (string) $row->uuid,
                    'title' => (string) $row->title,
                    'starts_at' => Carbon::parse($row->starts_at)->toIso8601String(),
                ])->all()),
            $count,
            $requests,
        );
    }
}
