<?php

declare(strict_types=1);

namespace App\Shared\Contracts;

use App\Models\User;
use App\Shared\Data\DataSubject;
use Carbon\CarbonImmutable;

/**
 * Whether a student is entitled to a course right now.
 *
 * Exists so Media can answer "may this person watch?" without reaching into
 * Learning's models, which Constitution III forbids. Same shape as
 * {@see GuardianDirectory}: Learning owns the enrolment and binds the
 * implementation, Media depends only on this interface.
 *
 * A query, not an event. Events report that something happened; this asks a
 * question that needs an answer before the next line runs.
 */
interface EnrollmentDirectory
{
    /**
     * Whether this user holds an active enrolment in this course.
     *
     * «Active» here and in every method below means «grants access»: `active`
     * or `completed` (a course at 100% keeps growing — owner decision 2026-09-23).
     *
     * Checked on every grant issue, not once per session: an enrolment that
     * lapses mid-course must stop the next playback request (FR-010).
     */
    public function hasActiveEnrollment(User $user, int $courseId): bool;

    /**
     * Whether this user holds an active enrolment with this teacher at all.
     *
     * ⚠️ This is NO LONGER the whole eligibility question for booking.
     *
     * 005 wrote it as the whole question, on the grounds that a student studying
     * with a teacher may book any of that teacher's sessions (FR-045), and that
     * asking course by course would make eligibility depend on which course the
     * session happened to be filed under.
     *
     * Spec 006's Q-7 supersedes that. The session price is a property of the
     * course, credits are bought for a course and spent on its sessions, and a
     * session with no course has no price at all. So booking IS course-bound
     * now: BookingEligibility asks this question for enrolment AND asks
     * AccountStanding whether that specific course is withheld.
     *
     * The method keeps its meaning and its callers — it is the enrolment half.
     * It is simply no longer sufficient on its own, which is why the change is
     * recorded here rather than left for whoever writes the charge path to
     * rediscover and settle by coin toss.
     *
     * `$teacherId` narrows it to one teacher's courses.
     */
    public function hasActiveEnrollmentInWorkspace(User $user, int $workspaceId, ?int $teacherId = null): bool;

    /**
     * When this user's LAST enrolment in this workspace stopped granting access,
     * or null when they never held one that ended (2026-09-28).
     *
     * The moment a former student became a prospect again: Community counts the
     * prospect's messages, and looks for the teacher's answer, from here — so a
     * reply written while they were still enrolled does not lift the cap on the
     * day they leave.
     *
     * ⚠️ READ FROM `updated_at` OF THE NON-GRANTING ROWS, because `enrollments`
     * has no «ended at» column and every writer that ends one
     * (`ChangeEnrollmentStatus`, `SubscriptionAccess`) is an Eloquent update,
     * which touches it. A later unrelated write to a lapsed row can only move
     * this LATER — the strict direction: fewer earlier replies count.
     */
    public function accessEndedAt(User $user, int $workspaceId, ?int $teacherId = null): ?CarbonImmutable;

    /**
     * Every course this user is actively enrolled in.
     *
     * The reason issuing grants for a list of lessons does not scale with the
     * length of the list: read entitlement once, filter in memory (SC-011).
     *
     * @return list<int>
     */
    public function activeCourseIdsFor(User $user): array;

    /**
     * Every workspace this user is actively studying in.
     *
     * ⚠️ IT IS NOT `activeCourseIdsFor()` MAPPED TO WORKSPACES, AND THE
     * DIFFERENCE IS WHAT IT EXISTS FOR. Both `exams.course_id` and
     * `assignments.course_id` are NULLABLE by design — a teacher may set one
     * paper for all their students — so a list narrowed by course alone hides
     * every course-less item from the very people it was written for.
     *
     * A student is a member of no workspace at all (only `AcceptInvitation` and
     * `CreateWorkspace` write that pivot), so «which teachers do I study with»
     * cannot be answered from `workspace_members` and has no other home: the
     * enrolment is the only row that says so.
     *
     * @return list<int>
     */
    public function activeWorkspaceIdsFor(User $user): array;

    /**
     * Every enrolment id this user holds, whatever its status (spec 013).
     *
     * ⚠️ DELIBERATELY NOT FILTERED BY STATUS, unlike every other method here. The
     * three above answer "is this person entitled RIGHT NOW"; this one answers
     * "which rows are about this person", and a lapsed enrolment is still their
     * record — a data-rights export that silently dropped last year's course would
     * be an incomplete answer to a legal request, which is the one failure mode
     * FR-016 names.
     *
     * It exists because `lesson_progress` carries NO user column at all: it reaches
     * its student only through `enrollment_id`. `Compliance` may not query
     * `enrollments` to find that out — Constitution III — and thirteen modules each
     * resolving it for themselves is the coupling {@see DataSubject}
     * was created to prevent. One question, one owner, one answer.
     *
     * @return list<int>
     */
    public function enrollmentIdsFor(User $user): array;

    /**
     * How far into the future a workspace's paid access still runs (013 · FR-036).
     *
     * ⚠️ TWO VALUES, AND THE BOOLEAN IS THE LOAD-BEARING ONE. `expires_at` is
     * nullable and null means access that does NOT expire, which is the default
     * shape of an enrolment here — so a single "latest date" would be null for an
     * ordinary workspace and a caller reading it as "nothing left to protect"
     * would delete every recording the day its teacher left. The flag says
     * "somebody's access has no end", which no date can express.
     *
     * Asked of the WORKSPACE rather than of a person: the question is when the
     * last of a departing teacher's students loses what they paid for, and that is
     * a property of the room, not of any one seat.
     *
     * @return array{0: CarbonImmutable|null, 1: bool} the latest expiry, and
     *                                                 whether any open-ended
     *                                                 access exists
     */
    public function accessHorizonFor(int $workspaceId): array;

    /**
     * Until when this user's access to each of these courses runs.
     *
     * Keyed by course id, and only for a course the user holds a granting
     * enrolment in — an absent key means no access at all. The value is the
     * LATEST `expires_at` across those enrolments, or null when any of them is
     * open-ended (null `expires_at` is access that does not expire, the default
     * shape of an enrolment here — the same trap `accessHorizonFor()` names).
     *
     * Asked where «is the student enrolled» is not enough: a subscription whose
     * end moved earlier still has its enrolment open, and what decides a seat is
     * whether the access runs to that seat's HOUR.
     *
     * @param  list<int>  $courseIds
     * @return array<int, CarbonImmutable|null>
     */
    public function accessEndsFor(User $user, array $courseIds): array;

    /**
     * Every (student, workspace) pair whose enrolment overlapped a period
     * (010 · FR-036).
     *
     * The report card is built by a platform job that knows a period and nothing
     * else, and this is what tells it whose card to build and which teachers owe
     * it a segment. Enrolment is the right discovery key because every source
     * the card reads presupposes one — an exam attempt carries `enrollment_id`,
     * a submission and a booking and a periodic review all gate on it — so a
     * pair absent from this list can have no data to report.
     *
     * ⚠️ DELIBERATELY NOT FILTERED BY STATUS, like `enrollmentIdsFor()` above and
     * unlike the three entitlement questions. The card is a record of a term that
     * has ended: a student who left in week six still sat the exams of weeks one
     * to five, and dropping them would silently publish an incomplete document
     * about exactly the person most likely to dispute it.
     *
     * @return list<array{student_user_id: int, workspace_id: int}>
     */
    public function enrolledPairsInPeriod(CarbonImmutable $from, CarbonImmutable $to): array;

    /**
     * Every student actively enrolled with this teacher — in one course, or in
     * all of them (010 · FR-043).
     *
     * ⚠️ ONE METHOD FOR BOTH SCOPES, because they are one question with a
     * narrower `WHERE`. Two methods is two places for the enrolment predicate to
     * be spelled, and the day they disagree an announcement reaches somebody
     * outside its scope — which is the one thing `FR-043` forbids and the one
     * thing `SC-016` measures.
     *
     * ⚠️ AND ACTIVE ONLY, unlike `enrolledPairsInPeriod()` above. That one builds
     * a record of a term that has ended, where a student who left in week six
     * still sat the first five weeks of exams. This one addresses people about
     * something happening next: a student whose enrolment lapsed is no longer in
     * the teacher's scope, and telling them the lesson has moved is a message
     * from a teacher they no longer study with.
     *
     * Returned sorted by id. In full by default; the announcement fan-out pages
     * it by KEYSET (`$afterUserId` · `$limit`) — each pass reads its own fifty
     * rather than the whole list again, and re-derives it, so an enrolment that
     * ended mid-walk is still dropped. Never by offset: the list shrinks as
     * enrolments end.
     *
     * @return list<int> user ids, ascending
     */
    public function activeStudentIdsFor(int $workspaceId, ?int $courseId = null, int $afterUserId = 0, ?int $limit = null): array;

    /**
     * Spec 043 — the list form of {@see activeStudentIdsFor()} for MANY courses
     * in one read: the students actively enrolled in any of them. A teacher's
     * scope is every course they own, so the per-course loop the confined
     * assistant could afford is a query per course here.
     *
     * @param  list<int>  $courseIds
     * @return list<int> user ids, ascending
     */
    public function activeStudentIdsForCourses(int $workspaceId, array $courseIds): array;

    /**
     * Spec 043 — {@see activeCourseIdsFor()} for many students in ONE read,
     * bounded to one workspace: student id → their actively enrolled course ids.
     * A student with none is absent from the map.
     *
     * @param  list<int>  $studentIds
     * @return array<int, list<int>>
     */
    public function activeCourseIdsForStudents(int $workspaceId, array $studentIds): array;
}
