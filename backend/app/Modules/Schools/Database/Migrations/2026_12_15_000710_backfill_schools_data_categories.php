<?php

declare(strict_types=1);

use Database\Seeders\DataCategorySeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Spec 041 · A9 — the four data categories (`student_school`,
 * `school_suggestion`, `broken_link_report`, `teacher_school`) delivered to
 * databases that already exist. `DataCategorySeeder::run()` is `firstOrCreate`
 * on the key, so it adds the new rows and leaves every edited one alone.
 *
 * Dated after the Schools tables and the `student_profiles` columns
 * (research A8, step 7): `CategoryRegistryCoverageTest` checks each row's table
 * and column against the live schema.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new DataCategorySeeder)->run();
    }

    /** Deliberately empty: the new tables must never sit uncovered by a category. */
    public function down(): void {}
};
