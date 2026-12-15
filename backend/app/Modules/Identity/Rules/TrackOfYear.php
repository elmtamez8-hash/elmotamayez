<?php

declare(strict_types=1);

namespace App\Modules\Identity\Rules;

use App\Modules\Marketplace\Models\SchoolYearTrack;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A track («علمي/أدبي») of ONE school year, by slug (spec 041 · FR-023أ).
 *
 * ⚠️ A track slug is unique per YEAR, not overall, so «science» of another
 * year is not this one. A year with no active track accepts nothing here.
 */
final class TrackOfYear implements ValidationRule
{
    /** @param  list<string>  $slugs  {@see self::slugsFor()} — read once by the request, which also asks whether the track is required. */
    public function __construct(private readonly array $slugs) {}

    /**
     * The active tracks of a year — empty for an unknown year or a year with none.
     *
     * @return list<string>
     */
    public static function slugsFor(?string $yearSlug): array
    {
        if ($yearSlug === null || $yearSlug === '') {
            return [];
        }

        /** @var list<string> $slugs */
        $slugs = SchoolYearTrack::query()
            ->where('is_active', true)
            ->whereHas('schoolYear', fn ($query) => $query->where('slug', $yearSlug))
            ->pluck('slug')
            ->all();

        return $slugs;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null) {
            return;
        }

        if (! is_string($value) || ! in_array($value, $this->slugs, true)) {
            $fail('اختر المسار من القائمة.');
        }
    }
}
