<?php

declare(strict_types=1);

namespace App\Modules\Identity\Actions;

use App\Models\User;
use App\Modules\Identity\Data\UpdateStudentStudiesData;
use App\Modules\Marketplace\Models\Region;
use App\Modules\Marketplace\Models\SchoolYearTrack;
use App\Modules\Marketplace\Support\SchoolYearDirectory;
use App\Shared\Actions\Action;
use App\Shared\Contracts\SchoolDirectory;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A student corrects their year, region, school or track (spec 022, spec 041 ·
 * US4) — a PARTIAL write: whatever the DTO leaves null stays as it is.
 *
 * ⚠️ THE RULES ARE ENFORCED HERE AS WELL AS AT THE DOOR (CLAUDE.md: the Action
 * is the one entry point). Outside a country where the school is required no
 * school column moves; a picked school is stored only when it is offered to
 * this student's country and stage — or is the school they already hold, which
 * a hidden school keeps for its linked students (US5-2); a track only when it
 * belongs to the year the student is left in.
 *
 * ⚠️ A YEAR THAT MOVES STAGE DOES NOT CLEAR THE SCHOOL. The spec keeps the old
 * school «until he picks» and the shelf answers `needs_school` meanwhile — so a
 * student is never left with neither the old school nor a new one.
 *
 * ⚠️ BUT A YEAR CHANGE ALWAYS CLEARS A TRACK IT WAS NOT GIVEN: a track belongs
 * to one year (data-model «تغيير الصف»), so last year's «علمي» is no track now.
 *
 * Identity calls no Action of the Schools module (constitution §III): the
 * suggestion is written, and the pending one dropped, through `SchoolDirectory`.
 */
class UpdateStudentStudies extends Action
{
    public function __construct(
        private readonly SchoolDirectory $schools,
        private readonly SchoolYearDirectory $years,
    ) {}

    public function handle(User $student, UpdateStudentStudiesData $data): User
    {
        $profile = $student->studentProfile ?? throw new DomainException('لا يوجد ملف طالب لهذا الحساب.');

        $country = strtoupper(trim((string) $student->country));
        $yearChanges = $data->schoolYearSlug !== null && $data->schoolYearSlug !== $profile->school_year_slug;
        $year = $data->schoolYearSlug ?? $profile->school_year_slug;
        $stage = $this->years->stageFor($year);
        $required = $this->schools->required($country);

        DB::transaction(function () use ($student, $profile, $data, $country, $yearChanges, $year, $stage, $required): void {
            $changes = [];

            if ($data->schoolYearSlug !== null) {
                $changes['school_year_slug'] = $data->schoolYearSlug;
            }

            if ($data->regionSlug !== null) {
                // The FK is `region_id` and the payload carries the slug — the
                // same split `RegisterStudent` resolves in the Action.
                $changes['region_id'] = Region::query()->where('slug', $data->regionSlug)->value('id');
            }

            if ($required && $data->trackSent) {
                $changes['school_year_track_id'] = $this->trackId($data->schoolYearTrackSlug, $year);
            } elseif ($yearChanges) {
                $changes['school_year_track_id'] = null;
            }

            $picked = $required && $data->schoolUuid !== null && $stage !== null;

            if ($picked) {
                $changes['school_id'] = $this->pickedSchoolId($profile->school_id, (string) $data->schoolUuid, $country, $stage);
            }

            $profile->forceFill($changes)->save();

            if ($picked) {
                $this->schools->dropPendingSuggestion((int) $student->getKey());
            } elseif ($required && $data->schoolName !== null && $stage !== null) {
                // Clears `school_id` and replaces the pending suggestion, inside
                // this transaction (research A7).
                $this->schools->suggest($student, $data->schoolName, $country, $stage);
            }
        });

        return $student->fresh() ?? $student;
    }

    /**
     * The id to store for a picked school: the school already held (hidden or
     * not), else one offered to this country and stage — anything else is the
     * door's refusal, repeated.
     */
    private function pickedSchoolId(?int $currentId, string $uuid, string $country, string $stage): int
    {
        if ($currentId !== null && ($this->schools->describe($currentId, null)['school']['uuid'] ?? null) === $uuid) {
            return $currentId;
        }

        return $this->schools->offeredSchoolId($uuid, $country, $stage)
            ?? throw ValidationException::withMessages(['school_uuid' => 'اختر مدرستك من القائمة.']);
    }

    /** An active track of THIS year, by slug — a slug is unique per year only. */
    private function trackId(?string $slug, ?string $year): ?int
    {
        if ($slug === null || $year === null) {
            return null;
        }

        $id = SchoolYearTrack::query()
            ->where('slug', $slug)
            ->where('is_active', true)
            ->whereHas('schoolYear', fn ($query) => $query->where('slug', $year))
            ->value('id');

        return $id === null ? null : (int) $id;
    }
}
