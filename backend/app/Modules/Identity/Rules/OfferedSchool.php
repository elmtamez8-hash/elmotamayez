<?php

declare(strict_types=1);

namespace App\Modules\Identity\Rules;

use App\Shared\Contracts\SchoolDirectory;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A school uuid the student may pick (spec 041 · FR-007) — shared by signup
 * (`RegisterStudentRequest`) and the settings/dashboard door
 * (`UpdateStudentStudiesRequest`).
 *
 * ⚠️ THE DOOR ASKS THE SCREEN'S PREDICATE. `SchoolDirectory::isOffered()` reads
 * `School::offeredFor()`, the scope `/signup/schools` is built from, so a hidden
 * school, a school of another stage or of another country is refused by the
 * rule that kept it off the list.
 *
 * ⚠️ EXCEPT THE SCHOOL THE STUDENT ALREADY HOLDS (research A6). A school the
 * platform hid keeps its linked students (US5-2), and the settings form sends
 * the stored school back on every save of it — refusing that would lock the
 * student out of changing their region until they picked another school.
 *
 * A null stage (an unknown year) passes here: the year's own rule reports it.
 */
final class OfferedSchool implements ValidationRule
{
    public function __construct(
        private readonly string $country,
        private readonly ?string $stageSlug,
        private readonly ?string $currentSchoolUuid = null,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $this->stageSlug === null) {
            return;
        }

        if ($this->currentSchoolUuid !== null && $value === $this->currentSchoolUuid) {
            return;
        }

        if (! app(SchoolDirectory::class)->isOffered($value, $this->country, $this->stageSlug)) {
            $fail('اختر مدرستك من القائمة.');
        }
    }
}
