<?php

declare(strict_types=1);

use App\Modules\Schools\Database\Seeders\SchoolsSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Spec 041 · T015 — the fifteen Qatari schools and their links reach a database
 * that exists.
 *
 * Dated after the Schools tables (`2026_12_15_0003xx`) and after the year-11
 * tracks backfill (`2026_12_15_000200`), because the seed names stages, years
 * and tracks and throws on any it cannot find. Every test database gets the
 * catalogue through this file too, inside `migrate:fresh`.
 *
 * `seedMissing()`, never `run()`: every school and link is editable from
 * `/admin`, and an overwrite here would undo an admin's work on every release.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new SchoolsSeeder)->seedMissing();
    }

    /** Deliberately empty: removing the rows takes every student's school away. */
    public function down(): void {}
};
