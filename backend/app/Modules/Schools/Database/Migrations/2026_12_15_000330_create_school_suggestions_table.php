<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 041 · FR-009…FR-012 — a school a student typed because it was not listed.
 *
 * Platform-owned, kind (أ): it is the student's own data, read by them and by
 * the platform's reviewer, never by a teacher (FR-021). No `workspace_id`.
 *
 * ⚠️ ONE PENDING SUGGESTION PER STUDENT IS A UNIQUE COLUMN, NOT A CHECK.
 * `pending_student_user_id` equals `student_user_id` while the row is pending
 * and is NULLed by the decision; a unique index carrying a nullable column
 * admits any number of NULLs on MySQL and SQLite alike, so decided rows never
 * collide and a double submit does (FR-012).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_suggestions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            // The account goes, the suggestion goes with it (A8).
            $table->foreignId('student_user_id')->constrained('users')->cascadeOnDelete();
            // As the student typed it.
            $table->string('name', 120);
            // `SchoolNameNormalizer` — what three spellings of one school share.
            $table->string('normalized_name', 120);
            $table->char('country', 2);
            // The stage at the time of the suggestion; the group is
            // `(normalized_name, stage_slug, country)`.
            $table->string('stage_slug', 40);
            // `SuggestionStatus` — a string with a backed enum, never `->enum()`.
            $table->string('status', 16)->default('pending');
            $table->unsignedBigInteger('pending_student_user_id')->nullable()->unique();
            // The school created or merged into. A school is never deleted, but
            // if one ever is, the decision record survives it.
            $table->foreignId('school_id')->nullable()->constrained('schools')->nullOnDelete();
            $table->string('reason', 500)->nullable();
            $table->unsignedBigInteger('decided_by_user_id')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            // The review screen's grouped read (research A7). Hand-named, and
            // under MySQL's 64 characters.
            $table->index(
                ['status', 'country', 'stage_slug', 'normalized_name'],
                'school_suggestions_queue_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('school_suggestions');
    }
};
