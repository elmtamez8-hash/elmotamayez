<?php

declare(strict_types=1);

namespace Database\Factories\Modules\Schools;

use App\Modules\Marketplace\Models\GradeLevel;
use App\Modules\Schools\Models\School;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<School> */
class SchoolFactory extends Factory
{
    protected $model = School::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => 'مدرسة '.fake()->unique()->numberBetween(1, 1000000),
            // No seed key: an admin-made school has none (research A8).
            'slug' => null,
            /*
            | ⚠️ `ZZ`, NOT `QA`. Fifteen Qatari schools are seeded by migration
            | into every test database, so a fixture in `QA` would share every
            | «schools of this country» read with them — and a count, a list or
            | a duplicate-name check would pass or fail on the seed, not on the
            | fixture. `ZZ` is a user-assigned ISO code no real country holds.
            | Use `->inCountry('QA')` where the test is ABOUT Qatar.
            */
            'country' => 'ZZ',
            'is_active' => true,
            'sort_order' => 0,
        ];
    }

    public function inCountry(string $country): static
    {
        return $this->state(['country' => $country]);
    }

    public function hidden(): static
    {
        return $this->state(['is_active' => false]);
    }

    /**
     * Attach stages by slug after creating — through the relation, so the
     * `SchoolStage` events fire exactly as they do from the panel.
     */
    public function withStages(string ...$stageSlugs): static
    {
        return $this->afterCreating(function (School $school) use ($stageSlugs): void {
            $school->stages()->attach(
                GradeLevel::query()->whereIn('slug', $stageSlugs)->pluck('id')->all(),
            );
        });
    }
}
