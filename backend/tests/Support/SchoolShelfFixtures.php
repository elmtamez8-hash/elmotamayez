<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use App\Modules\Identity\Models\StudentProfile;
use App\Modules\Marketplace\Models\GradeLevel;
use App\Modules\Marketplace\Models\SchoolYear;
use App\Modules\Schools\Models\School;
use App\Modules\Tenancy\Support\PlatformSettings;

/**
 * Fixtures for «كتبي» (spec 041 · US2).
 *
 * ⚠️ `ZZ`, NOT `QA`. Fifteen Qatari schools and their general links are seeded
 * into every test database, so a QA fixture shares every «links of this country»
 * read with them. {@see requireZz()} makes `ZZ` a required country too, and the
 * shelf tests live there.
 *
 * A class rather than Pest helpers: a Pest helper is a GLOBAL function, and four
 * files share these.
 */
final class SchoolShelfFixtures
{
    public static function requireZz(): void
    {
        PlatformSettings::set('schools.required_countries', ['QA', 'ZZ']);
    }

    /**
     * A student of `$country` in `$yearSlug` (null for a legacy student who has
     * only a stage, `$stageSlug`).
     */
    public static function student(
        ?string $yearSlug,
        ?School $school,
        ?int $trackId = null,
        string $country = 'ZZ',
        ?string $stageSlug = null,
    ): User {
        $user = User::factory()->create(['country' => $country, 'platform_role' => 'student']);

        StudentProfile::query()->create([
            'user_id' => $user->getKey(),
            'school_year_slug' => $yearSlug,
            'grade_level_slug' => $stageSlug,
            'school_id' => $school?->getKey(),
            'school_year_track_id' => $trackId,
        ]);

        return $user->refresh();
    }

    public static function yearId(string $slug): int
    {
        return (int) SchoolYear::query()->where('slug', $slug)->value('id');
    }

    public static function stageId(string $slug): int
    {
        return (int) GradeLevel::query()->where('slug', $slug)->value('id');
    }
}
