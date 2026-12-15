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
     * Record a school the student typed because it was not listed — replacing
     * their pending suggestion, and clearing their chosen school, in one
     * transaction (research A7).
     */
    public function suggest(User $student, string $name, string $country, string $stageSlug): void;

    /**
     * The student-facing description of a stored school and track, either of
     * which may be absent. A hidden school is still described: a linked student
     * keeps it (US5-2).
     *
     * @return array{school: array{uuid: string, name: string}|null, track: array{slug: string, name: string}|null}
     */
    public function describe(?int $schoolId, ?int $trackId): array;

    /** Whether a student of this country must name a school (FR-007). */
    public function required(?string $country): bool;

    /**
     * The countries where the school is required, as upper-case ISO codes.
     *
     * @return list<string>
     */
    public function requiredCountries(): array;
}
