<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Where a student's school is required (spec 041 · FR-007)
    |--------------------------------------------------------------------------
    |
    | ISO 3166-1 alpha-2 codes. A student whose country is listed must name a
    | school at signup; anyone else is never asked and stores none.
    |
    | ⚠️ THIS IS THE FALLBACK, NOT THE SETTING. The live value is the
    | `schools.required_countries` row in `platform_settings`, edited from
    | «إعدادات المنصّة» and read through `SchoolsSettings::requiredCountries()`.
    | It must never resolve to null: `PlatformSettingsSeeder` writes `get($key)`
    | into a NOT NULL column, and a null here would stop `db:seed` on MySQL.
    |
    */

    'required_countries' => ['QA'],

];
