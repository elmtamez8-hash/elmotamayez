<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 041 · FR-014…FR-016 — the external folders a school's students open.
 *
 * Platform reference data (kind ب). One row is one link for one stage of one
 * school, or for one year (and optionally one track) inside that stage — or,
 * with `school_id` NULL, a general link for every student of a country.
 *
 * ⚠️ TWO URLS, AND `shows` CHOOSES (FR-014أ). `original_url` is what the owner
 * sent, often a shortener; `resolved_url` is where it led on 2026-12-15. The
 * student opens the original by default, because whoever runs the shortener may
 * point it somewhere new while the resolved url stays on the old folder.
 *
 * `school_year_id`, `school_year_track_id` and `grade_level_id` carry no foreign
 * key — Marketplace rows, never deleted — and `SaveSchoolLink` is the guard that
 * the year sits in the stage and the track in the year.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_links', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            // NULL = a general link for every student of `country` (FR-016).
            $table->foreignId('school_id')->nullable()->constrained('schools')->cascadeOnDelete();
            // Copied from the school when there is one; the general link's own.
            $table->char('country', 2);
            // The stage. NULL only on a general link.
            $table->unsignedBigInteger('grade_level_id')->nullable();
            // Set = the link belongs to one year of that stage.
            $table->unsignedBigInteger('school_year_id')->nullable();
            // Set only beside a year, and only a track of that year.
            $table->unsignedBigInteger('school_year_track_id')->nullable();
            $table->string('title', 80)->nullable();
            // `https://` only, refused at the Action rather than trusted here.
            $table->string('original_url', 2048);
            $table->string('resolved_url', 2048)->nullable();
            // `LinkShows` — a string with a backed enum, never `->enum()` (A8).
            $table->string('shows', 16)->default('original');
            $table->unsignedSmallInteger('sort_order')->default(0);
            // The seed's own key (`qa-al-furqan:year-11:science`), so a re-seed
            // never revives or rewrites a link an admin edited or deleted. NULL
            // on every link an admin adds.
            $table->string('seed_key', 120)->nullable()->unique();
            $table->timestamps();

            // Hand-named, under MySQL's 64 characters.
            $table->index(['school_id', 'grade_level_id'], 'school_links_school_stage_index');
            // The general links of a country (`school_id IS NULL AND country = ?`).
            $table->index(['country', 'school_id'], 'school_links_country_school_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('school_links');
    }
};
