<?php

declare(strict_types=1);

namespace Database\Factories\Modules\Schools;

use App\Modules\Marketplace\Models\SchoolYear;
use App\Modules\Schools\Models\School;
use App\Modules\Schools\Models\SchoolBook;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * ⚠️ A ROW WITH NO FILE BEHIND IT. Enough for every shelf and policy test; a
 * test of the file door or the prune puts the bytes at `file_path` itself
 * (`Storage::fake('local')`), because writing files from a factory would break
 * SC-007's «only the four Actions write `school-books/`» for the whole suite.
 *
 * @extends Factory<SchoolBook>
 */
class SchoolBookFactory extends Factory
{
    protected $model = SchoolBook::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'school_id' => School::factory(),
            'school_year_id' => fn (): int => (int) (SchoolYear::query()->where('slug', 'year-10')->value('id')
                ?? SchoolYear::factory()->create()->getKey()),
            'school_year_track_id' => null,
            'subject_id' => null,
            'title' => 'كتاب '.fake()->numberBetween(1, 100000),
            'file_path' => 'school-books/'.Str::lower((string) Str::ulid()).'.pdf',
            'size_bytes' => 1024,
            'is_active' => true,
            'sort_order' => 0,
        ];
    }
}
