<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 041 · FR-023ب — the tracks inside one school year («علمي» / «أدبي»).
 *
 * Beside `school_years` because it is part of the same list: a student picks a
 * year and, where the year splits, a track inside it. Platform reference data
 * (constitution §I, kind ب): no `workspace_id`, written with the platform
 * permission `schools.manage`.
 *
 * ⚠️ `restrictOnDelete` ON THE YEAR, and no delete on the track either
 * (`SchoolYearTrackPolicy`): `student_profiles.school_year_track_id` and
 * `school_links`/`school_books` name this row with no foreign key behind them,
 * so a deleted track is a student in a track nothing can name. `is_active`
 * retires one instead.
 *
 * `name` is born a translatable JSON document (spec 055): the locale decides the
 * key, so it is `{"ar": "علمي"}` and never a bare string.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_year_tracks', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('school_year_id')->constrained('school_years')->restrictOnDelete();
            $table->json('name');
            // The seed key and the signup payload's value (A6: tracks travel by
            // slug). Unique per year, not platform-wide: «علمي» may exist under
            // two years one day, and each is its own row.
            $table->string('slug', 40);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            // Hand-named: MySQL refuses an identifier past 64 characters and
            // SQLite has no limit, so the deploy is the first place that sees it.
            $table->unique(['school_year_id', 'slug'], 'school_year_tracks_year_slug_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('school_year_tracks');
    }
};
