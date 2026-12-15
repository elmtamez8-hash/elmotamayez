<?php

declare(strict_types=1);

namespace App\Modules\Schools\Support;

use App\Models\User;
use App\Modules\Marketplace\Models\SchoolYearTrack;
use App\Modules\Schools\Models\School;
use App\Shared\Contracts\SchoolDirectory;
use LogicException;

/**
 * The Schools module's answer to {@see SchoolDirectory} (spec 041 · T012).
 *
 * Bound with `bind()` in `SchoolsServiceProvider`: it holds no memo, so a fresh
 * instance per resolution costs nothing and can never outlive a request.
 */
class EloquentSchoolDirectory implements SchoolDirectory
{
    public function isOffered(string $schoolUuid, string $country, string $stageSlug): bool
    {
        return School::query()
            ->where('uuid', $schoolUuid)
            ->offeredFor($country, $stageSlug)
            ->exists();
    }

    /**
     * ⚠️ NOT YET WIRED, AND IT SAYS SO RATHER THAN DOING NOTHING. The write is
     * `SuggestSchool` (spec 041 · T021, US1): delete the student's pending
     * suggestion, insert the new one, clear `student_profiles.school_id`, all in
     * one transaction. A silent no-op here would let a signup that typed its
     * school succeed with nothing stored — the student would never be linked.
     */
    public function suggest(User $student, string $name, string $country, string $stageSlug): void
    {
        throw new LogicException('SchoolDirectory::suggest() arrives with spec 041 · T021 (SuggestSchool).');
    }

    public function describe(?int $schoolId, ?int $trackId): array
    {
        $school = $schoolId === null
            ? null
            : School::query()->whereKey($schoolId)->first(['id', 'uuid', 'name']);

        $track = $trackId === null
            ? null
            : SchoolYearTrack::query()->whereKey($trackId)->first(['id', 'slug', 'name']);

        return [
            'school' => $school === null ? null : [
                'uuid' => $school->uuid,
                'name' => $school->name,
            ],
            'track' => $track === null ? null : [
                'slug' => $track->slug,
                'name' => $track->name,
            ],
        ];
    }

    public function required(?string $country): bool
    {
        if ($country === null || $country === '') {
            return false;
        }

        return in_array(strtoupper($country), $this->requiredCountries(), true);
    }

    public function requiredCountries(): array
    {
        return SchoolsSettings::requiredCountries();
    }
}
