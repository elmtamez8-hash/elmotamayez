<?php

declare(strict_types=1);

namespace App\Modules\Schools\Support;

use App\Modules\Tenancy\Support\PlatformSettings;

/**
 * The one place this module's operational values come from (spec 041 · R5).
 *
 * A `platform_settings` row an operator edits from «إعدادات المنصّة», falling
 * back to `config/schools.php` — the `SettlementSettings` shape.
 */
class SchoolsSettings
{
    /**
     * The countries whose students must name a school, as upper-case ISO codes.
     *
     * ⚠️ NORMALISED ON THE WAY OUT. The value is free JSON and the panel is not
     * its only writer, so a lower-case `qa` or a stray non-string is cleaned here
     * rather than trusted: a reader comparing against `QA` would otherwise answer
     * «not required» for every Qatari student, with nothing failing.
     *
     * @return list<string>
     */
    public static function requiredCountries(): array
    {
        $value = PlatformSettings::get('schools.required_countries', ['QA']);

        if (! is_array($value)) {
            return [];
        }

        $codes = [];

        foreach ($value as $code) {
            if (! is_string($code)) {
                continue;
            }

            $code = strtoupper(trim($code));

            if (preg_match('/^[A-Z]{2}$/', $code) === 1) {
                $codes[] = $code;
            }
        }

        return array_values(array_unique($codes));
    }
}
