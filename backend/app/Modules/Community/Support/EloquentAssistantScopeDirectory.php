<?php

declare(strict_types=1);

namespace App\Modules\Community\Support;

use App\Models\User;
use App\Modules\Community\Models\AssistantScope;
use App\Modules\Tenancy\Support\Roles;
use App\Shared\Contracts\AssistantScopeDirectory;
use App\Shared\Contracts\EnrollmentDirectory;
use Illuminate\Support\Facades\DB;

/**
 * The only implementation of {@see AssistantScopeDirectory} — since spec 043 the
 * STAFF scope of every reader, not the confinement of assistants alone.
 *
 * ⚠️ ONE RESOLVER. `primeScopes()` is the only place a scope is computed;
 * `scopedCourseIdsFor()` calls it with one id. Before 043 the «not an assistant
 * → unrestricted» answer was written twice, and the batch path (`whoMayActOnStudent`)
 * filled the same memo the single checks read — so a chat fan-out run first
 * would have marked a colleague teacher unrestricted for the rest of the request.
 *
 * ⚠️ `null` IS GRANTED, NEVER INFERRED. Only the `tenant-owner` pivot, the
 * workspace's `owner_user_id` and a super admin read «no course filter». Everyone
 * else — a teacher, a linked or paused assistant, platform staff with no pivot,
 * a student, a stranger, a role nobody anticipated — gets a LIST, possibly `[]`
 * (FR-006: fail closed).
 *
 * ⚠️ MEMOISED PER REQUEST (`scoped()` binding), and that is not an optimisation:
 * `isAssistantIn()` keys the financial wall's `Gate::before`, called on every
 * permission check. Every writer of `courses.teacher_user_id` or
 * `assistant_assignments.teacher_user_id` calls `forgetWorkspace()`.
 *
 * ⚠️ EVERY READ NAMES ITS WORKSPACE, never the ambient context.
 */
final class EloquentAssistantScopeDirectory implements AssistantScopeDirectory
{
    /** @var array<string, int|null> live assignment id per `{user}:{ws}` */
    private array $assignments = [];

    /** @var array<string, int|null> the assignment's linked teacher per `{user}:{ws}` */
    private array $linkedTeachers = [];

    /** @var array<string, list<int>|null> scoped course ids per `{user}:{ws}`; null = whole academy */
    private array $scopes = [];

    /** @var array<string, bool> owner, co-owner or super admin with no assignment, per `{user}:{ws}` */
    private array $wholeAcademy = [];

    /** @var array<string, bool> the OWNER's unconfined assistant, per `{user}:{ws}` */
    private array $ownersAssistant = [];

    /** @var array<string, bool> whether a live assignment carries scope rows, per `{user}:{ws}` */
    private array $confined = [];

    /** @var array<string, list<int>> active course ids per `{student}:{ws}` */
    private array $studentCourses = [];

    public function __construct(private readonly EnrollmentDirectory $enrollments) {}

    public function isAssistantIn(User $user, int $workspaceId): bool
    {
        $this->primeScopes([(int) $user->getKey()], $workspaceId);

        return $this->assignments[$this->key((int) $user->getKey(), $workspaceId)] !== null;
    }

    public function linkedTeacherOf(User $user, int $workspaceId): ?int
    {
        $this->primeScopes([(int) $user->getKey()], $workspaceId);

        return $this->linkedTeachers[$this->key((int) $user->getKey(), $workspaceId)];
    }

    public function actsForWholeAcademy(User $user, int $workspaceId): bool
    {
        $this->primeScopes([(int) $user->getKey()], $workspaceId);

        return $this->wholeAcademy[$this->key((int) $user->getKey(), $workspaceId)];
    }

    public function mayActOnCourse(User $user, int $workspaceId, ?int $courseId): bool
    {
        $scoped = $this->scopedCourseIdsFor($user, $workspaceId);

        if ($scoped === null) {
            return true;
        }

        // ⚠️ Work that hangs off no course is the owner's (FR-004): reading «no
        // course» as «no restriction» is a hole reachable by leaving a field empty.
        // The owner's own unconfined assistant does that work too (owner decision
        // 2026-12-21) — academy-wide and course-less, never a colleague's course.
        if ($courseId === null) {
            return $this->ownersAssistant[$this->key((int) $user->getKey(), $workspaceId)] ?? false;
        }

        return in_array($courseId, $scoped, true);
    }

    public function courselessCalendarsFor(User $user, int $workspaceId): ?array
    {
        if ($this->scopedCourseIdsFor($user, $workspaceId) === null) {
            return null;
        }

        if (! $this->isAssistantIn($user, $workspaceId)) {
            return [(int) $user->getKey()];
        }

        $teacher = $this->linkedTeacherOf($user, $workspaceId);

        return $teacher === null || $this->confined[$this->key((int) $user->getKey(), $workspaceId)] ? [] : [$teacher];
    }

    public function mayActOnSession(User $user, int $workspaceId, ?int $courseId, ?int $calendarUserId): bool
    {
        if ($courseId !== null) {
            return $this->mayActOnCourse($user, $workspaceId, $courseId);
        }

        // Whole academy, or a learner the staff scope does not bind.
        if ($this->scopedCourseIdsFor($user, $workspaceId) === null) {
            return true;
        }

        if ($calendarUserId === null) {
            return false;
        }

        // An assistant CONFINED to some courses is refused course-less work, as
        // before 043; an unconfined one runs their teacher's calendar.
        return $this->isAssistantIn($user, $workspaceId)
            ? ! $this->confined[$this->key((int) $user->getKey(), $workspaceId)]
                && $this->linkedTeacherOf($user, $workspaceId) === $calendarUserId
            : (int) $user->getKey() === $calendarUserId;
    }

    public function mayActOnStudent(User $user, int $workspaceId, int $studentUserId): bool
    {
        $scoped = $this->scopedCourseIdsFor($user, $workspaceId);

        if ($scoped === null) {
            return true;
        }

        if ($scoped === []) {
            return false;
        }

        $this->primeStudents([$studentUserId], $workspaceId);

        return array_intersect($scoped, $this->studentCourses[$studentUserId.':'.$workspaceId]) !== [];
    }

    public function scopedCourseIdsFor(User $user, int $workspaceId): ?array
    {
        $this->primeScopes([(int) $user->getKey()], $workspaceId);

        return $this->scopes[$this->key((int) $user->getKey(), $workspaceId)];
    }

    public function scopedStudentIdsFor(User $user, int $workspaceId): ?array
    {
        $scoped = $this->scopedCourseIdsFor($user, $workspaceId);

        if ($scoped === null) {
            return null;
        }

        // One read for every course in scope — a teacher's scope is all their
        // courses, so the per-course loop of the confined-assistant era is gone.
        return $this->enrollments->activeStudentIdsForCourses($workspaceId, $scoped);
    }

    public function whoMayActOnStudent(array $userIds, int $workspaceId, int $studentUserId): array
    {
        if ($userIds === []) {
            return [];
        }

        $this->primeScopes($userIds, $workspaceId);

        $allowed = [];

        foreach ($userIds as $userId) {
            // ⚠️ Read the memo by key, never `?? null`: a missing entry would read
            // as «whole academy». `primeScopes()` has just filled every key.
            $scoped = $this->scopes[$this->key($userId, $workspaceId)];

            if ($scoped === null) {
                $allowed[] = $userId;

                continue;
            }

            if ($scoped === []) {
                continue;
            }

            $this->primeStudents([$studentUserId], $workspaceId);

            if (array_intersect($scoped, $this->studentCourses[$studentUserId.':'.$workspaceId]) !== []) {
                $allowed[] = $userId;
            }
        }

        return $allowed;
    }

    public function whoMayActOnCourse(array $userIds, int $workspaceId, ?int $courseId): array
    {
        if ($userIds === []) {
            return [];
        }

        $this->primeScopes($userIds, $workspaceId);

        return array_values(array_filter($userIds, function (int $userId) use ($workspaceId, $courseId): bool {
            $scoped = $this->scopes[$this->key($userId, $workspaceId)];

            return $scoped === null || ($courseId !== null && in_array($courseId, $scoped, true));
        }));
    }

    public function primeStudents(array $studentIds, int $workspaceId): void
    {
        $unknown = array_values(array_filter(
            array_unique($studentIds),
            fn (int $id): bool => ! array_key_exists($id.':'.$workspaceId, $this->studentCourses),
        ));

        if ($unknown === []) {
            return;
        }

        $map = $this->enrollments->activeCourseIdsForStudents($workspaceId, $unknown);

        foreach ($unknown as $studentId) {
            $this->studentCourses[$studentId.':'.$workspaceId] = $map[$studentId] ?? [];
        }
    }

    public function forgetWorkspace(int $workspaceId): void
    {
        $suffix = ':'.$workspaceId;

        foreach ([&$this->assignments, &$this->linkedTeachers, &$this->scopes, &$this->wholeAcademy, &$this->ownersAssistant, &$this->confined, &$this->studentCourses] as &$memo) {
            foreach (array_keys($memo) as $key) {
                if (str_ends_with($key, $suffix)) {
                    unset($memo[$key]);
                }
            }
        }
    }

    /**
     * Drop the memoised scope of one person — `AddCreatedCourseToAssistantScope`
     * writes a scope row inside the request that read it.
     */
    public function forgetScopeOf(int $userId, int $workspaceId): void
    {
        unset($this->scopes[$this->key($userId, $workspaceId)]);
    }

    /** Drop every memo of one person — `AssistantAppointments` opens and closes assignments mid-request. */
    public function forgetAssignmentOf(int $userId, int $workspaceId): void
    {
        $key = $this->key($userId, $workspaceId);
        unset($this->assignments[$key], $this->linkedTeachers[$key], $this->scopes[$key], $this->wholeAcademy[$key], $this->ownersAssistant[$key], $this->confined[$key]);
    }

    /**
     * THE scope computation (research R2), four reads for any number of people:
     *
     *  | reader                                      | scope                                   |
     *  | `tenant-owner` pivot · `owner_user_id` · super admin | null (whole academy)           |
     *  | live assistant assignment, linked to T      | T's courses ∩ scope rows (none = all T's) |
     *  | live assistant assignment, no teacher       | [] — paused                             |
     *  | `teacher` pivot                             | own courses (`teacher_user_id`)         |
     *  | anyone else                                 | []                                      |
     *
     * The assignment wins over the pivot role: `AssistantAppointments` gives a
     * custom role an assignment, and that person works for one teacher.
     *
     * @param  list<int>  $userIds
     */
    private function primeScopes(array $userIds, int $workspaceId): void
    {
        $unknown = array_values(array_unique(array_filter(
            $userIds,
            fn (int $id): bool => ! array_key_exists($this->key($id, $workspaceId), $this->scopes)
                || ! array_key_exists($this->key($id, $workspaceId), $this->assignments),
        )));

        if ($unknown === []) {
            return;
        }

        // 1 · in ONE read: each person's pivot role here, the super admin flag,
        // their LIVE assignment here with its teacher, and the owner column — so
        // the owner and a teacher cost one query, an assistant three.
        $people = DB::table('users')
            ->leftJoin('workspace_members', function ($join) use ($workspaceId): void {
                $join->on('workspace_members.user_id', '=', 'users.id')
                    ->where('workspace_members.workspace_id', '=', $workspaceId);
            })
            ->leftJoin('assistant_assignments', function ($join) use ($workspaceId): void {
                $join->on('assistant_assignments.assistant_user_id', '=', 'users.id')
                    ->where('assistant_assignments.workspace_id', '=', $workspaceId)
                    ->whereNull('assistant_assignments.revoked_at');
            })
            ->whereIn('users.id', $unknown)
            ->select([
                'users.id', 'users.is_super_admin', 'workspace_members.role',
                'assistant_assignments.id as assignment_id', 'assistant_assignments.teacher_user_id',
            ])
            ->selectSub(DB::table('workspaces')->select('owner_user_id')->where('id', $workspaceId), 'workspace_owner')
            ->get();

        $roles = [];
        $superAdmins = [];
        $ownerId = 0;
        $assignments = collect();

        foreach ($people as $person) {
            $roles[(int) $person->id] = $person->role;

            if ($person->assignment_id !== null) {
                $assignments->put((int) $person->id, (object) [
                    'id' => (int) $person->assignment_id,
                    'teacher_user_id' => $person->teacher_user_id,
                ]);
            }

            $ownerId = (int) $person->workspace_owner;

            if ((bool) $person->is_super_admin) {
                $superAdmins[] = (int) $person->id;
            }
        }

        // 3 · the courses of every teacher involved — readers who teach, and the
        // teachers assistants are linked to. Deleted courses count: their owner
        // restores them.
        $teacherIds = [];

        foreach ($unknown as $userId) {
            $assignment = $assignments->get($userId);

            if ($assignment !== null) {
                if ($assignment->teacher_user_id !== null) {
                    $teacherIds[] = (int) $assignment->teacher_user_id;
                }
            } elseif (($roles[$userId] ?? null) === 'teacher') {
                $teacherIds[] = $userId;
            }
        }

        $coursesByTeacher = $teacherIds === []
            ? collect()
            : DB::table('courses')
                ->where('workspace_id', $workspaceId)
                ->whereIn('teacher_user_id', array_values(array_unique($teacherIds)))
                ->get(['id', 'teacher_user_id'])
                ->groupBy('teacher_user_id');

        // 4 · scope rows — through assignment ids just proved to be in this
        // workspace: `assistant_scopes` carries no `workspace_id` of its own.
        $scopeRows = $assignments->isEmpty()
            ? collect()
            : AssistantScope::query()
                ->whereIn('assistant_assignment_id', $assignments->pluck('id')->all())
                ->get(['assistant_assignment_id', 'course_id'])
                ->groupBy('assistant_assignment_id');

        foreach ($unknown as $userId) {
            $key = $this->key($userId, $workspaceId);
            $assignment = $assignments->get($userId);

            $this->assignments[$key] = $assignment === null ? null : (int) $assignment->id;
            $this->confined[$key] = $assignment !== null && $scopeRows->has($assignment->id);
            $this->linkedTeachers[$key] = $assignment?->teacher_user_id === null ? null : (int) $assignment->teacher_user_id;

            $ownsAcademy = in_array($userId, $superAdmins, true)
                || $userId === $ownerId
                || ($roles[$userId] ?? null) === 'tenant-owner';

            // Owner decision 2026-12-21: the OWNER's assistant, confined to no
            // courses, does the owner's academy-wide and course-less work (the
            // freeze, «all students», a course-less exam) — and still only the
            // owner's own courses: a colleague's stay closed.
            $this->ownersAssistant[$key] = $assignment !== null
                && $ownerId !== 0
                && $this->linkedTeachers[$key] === $ownerId
                && ! $this->confined[$key];

            $this->wholeAcademy[$key] = $assignment === null && $ownsAcademy;

            if ($this->wholeAcademy[$key]) {
                $this->scopes[$key] = null;

                continue;
            }

            // A LEARNER — a student pivot, or no pivot at all (a self-registered
            // student is a member of no workspace) — is not staff: the staff
            // scope does not bind them (`null`, as before 043), the learner
            // branches decide, and they hold no staff permission to widen.
            if ($assignment === null && in_array($roles[$userId] ?? null, [null, Roles::STUDENT], true)) {
                $this->scopes[$key] = null;

                continue;
            }

            if ($assignment !== null) {
                $teacher = $this->linkedTeachers[$key];

                if ($teacher === null) {
                    $this->scopes[$key] = [];

                    continue;
                }

                $teacherCourses = $this->ids($coursesByTeacher->get($teacher, collect()), 'id');
                $rows = $this->ids($scopeRows->get($assignment->id, collect()), 'course_id');

                $this->scopes[$key] = $rows === []
                    ? $teacherCourses
                    : array_values(array_intersect($teacherCourses, $rows));

                continue;
            }

            $this->scopes[$key] = ($roles[$userId] ?? null) === 'teacher'
                ? $this->ids($coursesByTeacher->get($userId, collect()), 'id')
                : [];
        }
    }

    /**
     * @param  iterable<object>  $rows
     * @return list<int>
     */
    private function ids(iterable $rows, string $column): array
    {
        $ids = [];

        foreach ($rows as $row) {
            $ids[] = (int) $row->{$column};
        }

        sort($ids);

        return $ids;
    }

    private function key(int $userId, int $workspaceId): string
    {
        return $userId.':'.$workspaceId;
    }
}
