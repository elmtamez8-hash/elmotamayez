<?php

declare(strict_types=1);

namespace Database\Factories\Modules\Marketplace;

use App\Modules\Marketplace\Models\SchoolYear;
use App\Modules\Marketplace\Models\SchoolYearTrack;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<SchoolYearTrack> */
class SchoolYearTrackFactory extends Factory
{
    protected $model = SchoolYearTrack::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            // An EXISTING year first, as `SchoolYearFactory` does with stages:
            // the taxonomy is seeded before every Feature test, and a fresh year
            // here would hang the track off a year no student is in.
            'school_year_id' => fn (): int => SchoolYear::query()->where('slug', 'year-11')->value('id')
                ?? SchoolYear::factory()->create()->getKey(),
            'name' => 'مسار '.fake()->unique()->numberBetween(1, 100000),
            'slug' => 'track-'.Str::lower(Str::random(10)),
            'is_active' => true,
            'sort_order' => 0,
        ];
    }
}
