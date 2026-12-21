<?php

declare(strict_types=1);

namespace App\Shared\Contracts;

use App\Models\User;

/**
 * WHERE a member of the academy's staff may act — the STAFF scope (spec 043).
 *
 * Here rather than inside `Community` so `Assessments`, `Courses` and
 * `LiveSessions` can ask without reaching into another module's models
 * (Constitution III). Community owns the rows and binds the implementation.
 * (The name predates 043; the mechanical rename to `StaffScopeDirectory` is
 * the last batch of that spec.)
 *
 * ⚠️ IT ANSWERS "WHERE", NEVER "WHAT". What someone may do is a spatie
 * permission; this only narrows the ground. Every caller asks BOTH.
 *
 * ⚠️ SINCE 043 IT NARROWS EVERYBODY, AND `null` IS GRANTED, NEVER INFERRED.
 * The owner (the `tenant-owner` pivot or `workspaces.owner_user_id`) and a super
 * admin act on the whole academy (`null`). A teacher acts on the courses whose
 * `teacher_user_id` is them; an assistant on their linked teacher's courses,
 * narrowed by their scope rows; a paused assistant, platform staff with no pivot,
 * a student pivot, a stranger and any unknown role on NOTHING (`[]`). Before 043
 * this returned «unrestricted» for anyone who was not an assistant, and reading
 * that as «may act» is the misuse 043 removed.
 */
interface AssistantScopeDirectory
{
    /**
     * Whether this user holds a LIVE assistant assignment in this workspace —
     * the key of the financial wall (`FR-003`), asked on every permission check.
     */
    public function isAssistantIn(User $user, int $workspaceId): bool;

    /** The teacher a live assistant works for, or null (not an assistant, or paused). */
    public function linkedTeacherOf(User $user, int $workspaceId): ?int;

    /**
     * Whether this user acts for the WHOLE academy: the owner, a co-owner
     * (`tenant-owner` pivot, owner decision 2026-12-21) or a super admin. Fails
     * closed. The question every owner-only door asks (FR-004).
     */
    public function actsForWholeAcademy(User $user, int $workspaceId): bool;

    /**
     * Whether this user may act on this course. ⚠️ A NULL course — academy-wide
     * or course-less work — is the owner's (FR-004), shared only with the
     * owner's own unconfined assistant (owner decision 2026-12-21), who still
     * reaches no colleague's course: «no course» never reads as «no restriction».
     */
    public function mayActOnCourse(User $user, int $workspaceId, ?int $courseId): bool;

    /**
     * Whether this user may act on this student: an active enrolment in a course
     * within the user's scope. A private conversation carries no course, which is
     * why this exists beside {@see mayActOnCourse()}.
     */
    public function mayActOnStudent(User $user, int $workspaceId, int $studentUserId): bool;

    /**
     * Spec 043, R5 — whether this user may act on a live session: a session
     * with a course is that course's question; a course-less one belongs to its
     * CALENDAR — its teacher, whole-academy staff, or the assistant linked to
     * that teacher. `$calendarUserId` is the session's `teacherProfile->user_id`.
     */
    public function mayActOnSession(User $user, int $workspaceId, ?int $courseId, ?int $calendarUserId): bool;

    /**
     * `mayActOnSession()` for a list of COURSE-LESS sessions: the calendar
     * owners (user ids) whose course-less sessions this user may act on, or
     * `null` for the whole academy.
     *
     * @return list<int>|null
     */
    public function courselessCalendarsFor(User $user, int $workspaceId): ?array;

    /**
     * The course ids this user may act on, or `null` for the whole academy.
     *
     * ⚠️ `null` AND `[]` ARE DIFFERENT ANSWERS: `null` is «filter nothing», `[]`
     * is «nothing» — a teacher with no course, a paused assistant, anyone unknown.
     * Never test `=== null` to mean «not a confined assistant»: ask
     * {@see actsForWholeAcademy()} or {@see isAssistantIn()}.
     *
     * @return list<int>|null
     */
    public function scopedCourseIdsFor(User $user, int $workspaceId): ?array;

    /**
     * The list form of {@see mayActOnStudent()}: students actively enrolled in any
     * course of the scope, or `null` for the whole academy.
     *
     * @return list<int>|null user ids, ascending
     */
    public function scopedStudentIdsFor(User $user, int $workspaceId): ?array;

    /**
     * Of these people, the ones who may act on this student — batched for a
     * fan-out, at a fixed number of reads.
     *
     * @param  list<int>  $userIds
     * @return list<int> the subset that passes, in input order
     */
    public function whoMayActOnStudent(array $userIds, int $workspaceId, int $studentUserId): array;

    /**
     * Of these people, the ones who may act on this course — batched for a
     * fan-out (the broken-link report, delivery). Null course = owners only.
     *
     * @param  list<int>  $userIds
     * @return list<int> the subset that passes, in input order
     */
    public function whoMayActOnCourse(array $userIds, int $workspaceId, ?int $courseId): array;

    /**
     * Read the active courses of many students in one query, before a list asks
     * {@see mayActOnStudent()} per row.
     *
     * @param  list<int>  $studentIds
     */
    public function primeStudents(array $studentIds, int $workspaceId): void;

    /**
     * Drop every memo for this workspace. Called by every writer of
     * `courses.teacher_user_id` or `assistant_assignments.teacher_user_id`, so a
     * check later in the same request reads the new owner.
     */
    public function forgetWorkspace(int $workspaceId): void;
}
