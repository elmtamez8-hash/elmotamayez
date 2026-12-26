<?php

declare(strict_types=1);

namespace App\Shared\Contracts;

use App\Models\User;
use DateTimeInterface;

/**
 * Whether a student's access is currently withheld for money owed.
 *
 * Exists so Media can refuse a high-value asset, and LiveSessions can refuse a
 * booking, without reaching into Payments' models. Payments owns the balance and
 * binds the implementation; the callers depend only on this interface. Same
 * shape as {@see EnrollmentDirectory}, and asked at the same moments — issuing a
 * grant, and taking a seat.
 *
 * ⚠️ Withholding is BY COURSE, never by workspace. A student who owes for
 * physics and has paid for maths must keep the maths notes: answering per
 * workspace closes both, which is not a rounding error but the wrong answer for
 * a paid-up course.
 *
 * ⚠️ And it is FORBIDDEN inside an API Resource. A Resource runs once per row,
 * so a call there is an N+1 by construction — read entitlement once with
 * {@see self::withheldCourseIdsFor()} and filter in memory (SC-011).
 */
interface AccountStanding
{
    /**
     * Whether this student is withheld in this specific course right now.
     *
     * Derived, not stored: there is no `access_holds` table, because a stored
     * flag is a row someone must remember to clear, and FR-033 promises the hold
     * lifts "immediately, with no manual intervention". Deriving it makes that
     * true by construction — the same shape as `is_publicly_listed`.
     */
    public function isWithheld(User $student, int $courseId): bool;

    /**
     * Withheld AND below zero in this course — the question for something already
     * paid for in full. In a prepaid workspace `isWithheld()` is also true of a
     * student with no credits at all: right for a lesson not yet paid for, wrong
     * for a book whose price has been approved.
     */
    public function isWithheldForDebt(User $student, int $courseId): bool;

    /**
     * How many credits would restore this student in this course, or 0 when they
     * are not withheld in it.
     *
     * On the contract rather than left to each refuser, because FR-032 requires
     * the refusal to state the amount needed and the way to pay — and a refuser
     * outside Payments cannot compute it without reaching into a balance it is
     * not allowed to know about. Each caller phrases its own sentence around the
     * number; only the number crosses the boundary.
     */
    public function creditsNeededFor(User $student, int $courseId): int;

    /**
     * Both halves of one refusal, read ONCE.
     *
     * ⛔ **THE TWO METHODS ABOVE ARE ASKED TOGETHER, AND ASKING THEM SEPARATELY
     * READ THE SAME BALANCE TWICE.** Every refuser in the product needs the
     * verdict AND the number in the same breath — FR-032 requires the sentence
     * to name the amount — so `isWithheld()` returning true is always followed
     * by `creditsNeededFor()`, and each of them walks the student's account, the
     * balance rows, the workspace and its exam window from scratch. Measured on
     * `/class-sessions/{s}/eligibility` for a student with no credits: **16
     * queries before, 12 after** — four rows that were each read twice. (The
     * `enrollments` read that still appears twice is somebody else's: it is
     * there on the funded path too, where the number below is never asked for.)
     *
     * So the two stay on the contract — `IssueStoreAccess` asks the verdict
     * alone and `NotifyAccessChange` asks the number alone, and neither should
     * carry an answer it does not use — and this one exists for the callers that
     * need both. A memo behind the old pair was the other candidate and was
     * rejected: a caller that holds one instance across a loop and releases
     * credits inside it would read a cached verdict that outlived the balance
     * it describes.
     *
     * Asked about a SEAT, pass the session's type (`ClassSessionType` value) and
     * start: a subscription lifts withholding only for the room size it was sold
     * for and only on a day it covers. Asked about content, leave both null.
     *
     * `other_type` is there only on a refused seat whose student holds free credit
     * for the OTHER kind of lesson, so the refusal can say so without a second read.
     *
     * @return array{withheld: bool, credits_needed: int, other_type?: true}
     */
    public function refusalFor(User $student, int $courseId, ?string $sessionType = null, ?DateTimeInterface $moment = null, ?int $cohortId = null): array;

    /**
     * Every course in which this student is currently withheld.
     *
     * The bulk form is mandatory, not a convenience: both sibling contracts
     * carry one for the same reason (EnrollmentDirectory::activeCourseIdsFor,
     * SessionAttendanceDirectory::bookedLessonIdsFor). Issuing grants for a list
     * of lessons must not scale with the length of the list.
     *
     * @return list<int>
     */
    public function withheldCourseIdsFor(User $student): array;
}
