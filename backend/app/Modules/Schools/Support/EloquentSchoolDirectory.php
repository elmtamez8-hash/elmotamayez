<?php

declare(strict_types=1);

namespace App\Modules\Schools\Support;

use App\Models\User;
use App\Modules\Marketplace\Models\SchoolYearTrack;
use App\Modules\Schools\Actions\SuggestSchool;
use App\Modules\Schools\Enums\SuggestionStatus;
use App\Modules\Schools\Models\School;
use App\Modules\Schools\Models\SchoolSuggestion;
use App\Shared\Contracts\SchoolDirectory;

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
        return $this->offeredSchoolId($schoolUuid, $country, $stageSlug) !== null;
    }

    public function offeredSchoolId(string $schoolUuid, string $country, string $stageSlug): ?int
    {
        $id = School::query()
            ->where('uuid', $schoolUuid)
            ->offeredFor($country, $stageSlug)
            ->value('id');

        return $id === null ? null : (int) $id;
    }

    public function suggest(User $student, string $name, string $country, string $stageSlug): void
    {
        app(SuggestSchool::class)->handle($student, $name, $country, $stageSlug);
    }

    public function dropPendingSuggestion(int $studentUserId): void
    {
        SchoolSuggestion::query()->where('pending_student_user_id', $studentUserId)->delete();
    }

    public function pendingSuggestion(int $studentUserId): ?array
    {
        $suggestion = SchoolSuggestion::query()
            ->where('pending_student_user_id', $studentUserId)
            ->first(['id', 'name', 'status']);

        return $suggestion === null ? null : [
            'name' => $suggestion->name,
            'status' => SuggestionStatus::Pending->value,
        ];
    }

    public function booksAvailable(User $user): bool
    {
        return app(BookShelf::class)->available($user);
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
