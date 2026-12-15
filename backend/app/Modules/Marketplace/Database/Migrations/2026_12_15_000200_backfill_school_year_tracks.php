<?php

declare(strict_types=1);

use Database\Seeders\TaxonomySeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Spec 041 · T006 — «علمي» and «أدبي» under year 11, on a database that exists.
 *
 * `TaxonomySeeder` writes the tracks guarded by `Schema::hasTable`, because every
 * earlier taxonomy backfill (`2026_08_31_000100`, `2026_09_01_000200`,
 * `2026_09_10_000100`) runs before `create_school_year_tracks` and must not
 * write to a table that is not there yet. This one runs after the table and
 * calls the same method again; `firstOrCreate` makes the repeat free.
 *
 * `seedMissing()`, never `run()`: every row is editable from `/admin`, and an
 * overwrite here would reset an operator's renaming on every release.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new TaxonomySeeder)->seedMissing();
    }

    /** Deliberately empty: removing the rows empties the students' track picker. */
    public function down(): void {}
};
