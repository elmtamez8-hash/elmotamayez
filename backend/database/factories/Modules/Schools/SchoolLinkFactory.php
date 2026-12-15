<?php

declare(strict_types=1);

namespace Database\Factories\Modules\Schools;

use App\Modules\Marketplace\Models\GradeLevel;
use App\Modules\Schools\Enums\LinkShows;
use App\Modules\Schools\Models\School;
use App\Modules\Schools\Models\SchoolLink;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<SchoolLink> */
class SchoolLinkFactory extends Factory
{
    protected $model = SchoolLink::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'school_id' => School::factory(),
            // The school's own country, as `SaveSchoolLink` derives it.
            'country' => fn (array $attributes): string => (string) (School::query()
                ->whereKey($attributes['school_id'])
                ->value('country') ?? 'ZZ'),
            'grade_level_id' => fn (): ?int => GradeLevel::query()->where('slug', 'secondary')->value('id'),
            'school_year_id' => null,
            'school_year_track_id' => null,
            'title' => null,
            'original_url' => 'https://example.com/folders/'.Str::random(16),
            'resolved_url' => null,
            'shows' => LinkShows::Original,
            'sort_order' => 0,
            'seed_key' => null,
        ];
    }

    /** A general link for every student of a country (FR-016). */
    public function general(string $country = 'ZZ'): static
    {
        return $this->state([
            'school_id' => null,
            'country' => $country,
            'grade_level_id' => null,
        ]);
    }
}
