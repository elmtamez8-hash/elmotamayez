<?php

declare(strict_types=1);

namespace App\Shared\Contracts;

use App\Models\User;

/**
 * What another module may ask about schools (spec 041 · research R6).
 *
 * ⚠️ THE SEAM, NOT A CONVENIENCE. Identity writes `student_profiles.school_id`
 * at signup and in the settings, and `UserResource` describes it — but Identity
 * calls no Action of the Schools module (constitution §III). It asks this
 * contract, which Schools implements and binds; the `GuardianDirectory` shape.
 */
interface SchoolDirectory
{
    /**
     * Whether a student of this country and stage may pick the school.
     *
     * ⚠️ THE DOOR READS THE SCREEN'S PREDICATE (`School::offeredFor()`), so a
     * hidden school, another stage or another country is refused by the same
     * rule that kept it off the list.
     */
    public function isOffered(string $schoolUuid, string $country, string $stageSlug): bool;

    /**
     * The row id behind an offered school, or null when it is not offered — the
     * same predicate as {@see isOffered()}, answered as the id Identity stores
     * in `student_profiles.school_id`. Identity never reads `schools` itself
     * (research A8), so this is the only way a uuid becomes an id there.
     */
    public function offeredSchoolId(string $schoolUuid, string $country, string $stageSlug): ?int;

    /**
     * Record a school the student typed because it was not listed — replacing
     * their pending suggestion, and clearing their chosen school, in one
     * transaction (research A7).
     */
    public function suggest(User $student, string $name, string $country, string $stageSlug): void;

    /**
     * The student picked a school from the list, so their pending suggestion has
     * nothing left to do (spec 041 · contracts «PATCH /me/student-profile»).
     * Deleted rather than decided: nobody reviewed it, and a row left pending
     * would keep the student in the admin's queue — and, approved later, would
     * relink them to the school they just stopped naming.
     */
    public function dropPendingSuggestion(int $studentUserId): void;

    /**
     * The student-facing description of a stored school and track, either of
     * which may be absent. A hidden school is still described: a linked student
     * keeps it (US5-2).
     *
     * @return array{school: array{uuid: string, name: string}|null, track: array{slug: string, name: string}|null}
     */
    public function describe(?int $schoolId, ?int $trackId): array;

    /**
     * The student's PENDING suggestion, or null (spec 041 · US3-6).
     *
     * Pending only: a decided one has done its work — an approval or a merge
     * linked the student, a rejection sent them back to «اختر مدرستك» and told
     * them so in a notification (FR-013).
     *
     * @return array{name: string, status: string}|null
     */
    public function pendingSuggestion(int $studentUserId): ?array;

    /**
     * Whether «كتبي» has anything to say to this account — the sidebar's and
     * `/auth/me`'s `books_available` (research A4). Answered by the Schools
     * module's shelf, never re-derived by a reader.
     */
    public function booksAvailable(User $user): bool;

    /** Whether a student of this country must name a school (FR-007). */
    public function required(?string $country): bool;

    /**
     * The countries where the school is required, as upper-case ISO codes.
     *
     * @return list<string>
     */
    public function requiredCountries(): array;
}
