<?php

declare(strict_types=1);

namespace App\Modules\Schools\Actions\Public;

use App\Modules\Marketplace\Models\GradeLevel;
use App\Modules\Marketplace\Support\MarketplaceCache;
use App\Modules\Schools\Models\School;
use App\Modules\Schools\Support\SchoolsSettings;
use App\Shared\Actions\Action;
use Illuminate\Support\Facades\Cache;

/**
 * The schools a student may pick at signup (spec 041 · FR-003, A6).
 *
 * ⚠️ AN OBJECT, NOT A LIST, and the first key is the reason: the form takes
 * «is the school required here?» from `required_countries` rather than from a
 * country code written into the frontend, so changing the platform setting
 * changes the form with no deploy (the setting's save flushes this key).
 *
 * ⚠️ THE SAME PREDICATE AS THE DOOR. A row is listed with each stage it is
 * offered for — `School::scopeOfferedFor()` is `is_active` + country + an
 * ACTIVE stage, and this read is that scope with the stage left open: an active
 * school only, and only its active stages. A school with none is not listed,
 * because no student could pick it.
 *
 * Cached under `signup:schools` — the `signup:` prefix keeps it out of the
 * marketplace's flat namespace (`marketplace.md`). `School::saved` and
 * `SchoolStage`'s own events flush it.
 */
class ListSignupSchools extends Action
{
    /**
     * @return array{required_countries: list<string>, schools: list<array{uuid: string, name: string, country: string, stages: list<string>}>}
     */
    public function handle(): array
    {
        /** @var array{required_countries: list<string>, schools: list<array{uuid: string, name: string, country: string, stages: list<string>}>} */
        return Cache::remember(
            MarketplaceCache::key('signup:schools'),
            MarketplaceCache::ttl(),
            fn (): array => [
                'required_countries' => SchoolsSettings::requiredCountries(),
                'schools' => $this->schools(),
            ],
        );
    }

    /** @return list<array{uuid: string, name: string, country: string, stages: list<string>}> */
    private function schools(): array
    {
        $rows = [];

        School::query()
            ->where('is_active', true)
            ->with(['stages' => fn ($stages) => $stages
                ->where('grade_levels.is_active', true)
                ->orderBy('grade_levels.sort_order')
                ->select(['grade_levels.id', 'grade_levels.slug'])])
            ->orderBy('sort_order')
            ->orderBy('id')
            // `id` is selected for the eager load and never leaves this method.
            ->get(['id', 'uuid', 'name', 'country'])
            ->each(function (School $school) use (&$rows): void {
                $stages = array_values($school->stages
                    ->map(fn (GradeLevel $stage): string => (string) $stage->slug)
                    ->all());

                if ($stages === []) {
                    return;
                }

                $rows[] = [
                    'uuid' => $school->uuid,
                    'name' => $school->name,
                    'country' => $school->country,
                    'stages' => $stages,
                ];
            });

        return $rows;
    }
}
