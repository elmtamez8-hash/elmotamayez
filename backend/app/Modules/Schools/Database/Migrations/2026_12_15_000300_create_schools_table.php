<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 041 — the schools and the stages each one serves.
 *
 * Platform reference data (constitution §I, kind ب): no `workspace_id`, written
 * only with the platform permission `schools.manage`. There is one «الفرقان»
 * for the product, read by every student who studies there whoever teaches them.
 *
 * ⚠️ NEVER DELETED, ONLY HIDDEN. `student_profiles.school_id` names a school
 * with no foreign key behind it (the `region_id` pattern), so a deleted row is a
 * student at a school nothing can name. `is_active = false` takes a school off
 * the signup list and leaves every linked student their shelf (US5-2).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('schools', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            // Translatable (spec 055): `{"ar": "الفرقان"}`, never a bare string.
            $table->json('name');
            // The seed key and nothing else — never in a payload, never edited.
            // NULLABLE (research A8): a school an admin creates or approves from
            // a suggestion has no seed behind it, and a unique index carrying a
            // nullable column admits any number of NULLs on both engines.
            $table->string('slug', 80)->nullable()->unique();
            $table->char('country', 2);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            // The signup list and the door both ask «visible schools of this
            // country», and the suggestion review asks «a school of this country
            // by this name».
            $table->index(['country', 'is_active'], 'schools_country_active_index');
        });

        /*
        | ⚠️ `grade_level_id` HAS NO FOREIGN KEY: `grade_levels` belongs to
        | Marketplace, and the stages are never deleted (`TaxonomyPolicy`). The
        | school side cascades, so the pivot dies with its school — which is a
        | row nothing deletes either, but the pair must never outlive it.
        */
        Schema::create('school_stage', function (Blueprint $table): void {
            $table->foreignId('school_id')->constrained('schools')->cascadeOnDelete();
            $table->unsignedBigInteger('grade_level_id');

            $table->primary(['school_id', 'grade_level_id']);
            // «Which schools serve this stage» is the signup filter's direction.
            $table->index('grade_level_id', 'school_stage_grade_level_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('school_stage');
        Schema::dropIfExists('schools');
    }
};
