<?php

declare(strict_types=1);

namespace Database\Factories\Modules\Schools;

use App\Models\User;
use App\Modules\Schools\Enums\SuggestionStatus;
use App\Modules\Schools\Models\SchoolSuggestion;
use App\Modules\Schools\Support\SchoolNameNormalizer;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SchoolSuggestion> */
class SchoolSuggestionFactory extends Factory
{
    protected $model = SchoolSuggestion::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'student_user_id' => User::factory(),
            'name' => 'مدرسة الوكرة',
            'normalized_name' => fn (array $attributes): string => SchoolNameNormalizer::normalize((string) $attributes['name']),
            'country' => 'ZZ',
            'stage_slug' => 'preparatory',
            'status' => SuggestionStatus::Pending,
            // Pending ⇒ the one-per-student column carries the student (FR-012).
            'pending_student_user_id' => fn (array $attributes): mixed => $attributes['student_user_id'],
            'school_id' => null,
            'reason' => null,
            'decided_by_user_id' => null,
            'decided_at' => null,
        ];
    }

    public function decided(SuggestionStatus $status = SuggestionStatus::Rejected): static
    {
        return $this->state([
            'status' => $status,
            'pending_student_user_id' => null,
            'decided_at' => now(),
        ]);
    }
}
