<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 041 · FR-015 — a PDF book of one school year, stored by the platform.
 *
 * Platform reference data (kind ب). The file lives on the private `local` disk
 * at `school-books/{ulid}.pdf`, and `file_path` is never in any payload.
 *
 * ⚠️ SC-007: EVERY ROW HAS ONE FILE AND EVERY FILE HAS ONE ROW. Nothing writes
 * into `school-books/` but `StoreSchoolBook`, `ReplaceSchoolBookFile`,
 * `DeleteSchoolBook` and `PruneOrphanSchoolBookFiles` (research A2).
 *
 * `title` is a plain `string(160)` (A8): the translatable document stays on the
 * two catalogues that need it, `schools.name` and `school_year_tracks.name`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_books', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            // A school is never deleted (it is hidden), and a book under one
            // must not vanish with it if somebody ever tries.
            $table->foreignId('school_id')->constrained('schools')->restrictOnDelete();
            $table->unsignedBigInteger('school_year_id');
            $table->unsignedBigInteger('school_year_track_id')->nullable();
            // A subject retired by deletion leaves the book for every teacher
            // of the stage rather than for none (A8).
            $table->foreignId('subject_id')->nullable()->constrained('subjects')->nullOnDelete();
            $table->string('title', 160);
            $table->string('file_path', 255);
            // ≤ 50 MB by the Action, far under 2^32 — MySQL strict mode would
            // refuse a value the column cannot hold, and SQLite would not.
            $table->unsignedInteger('size_bytes');
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['school_id', 'school_year_id'], 'school_books_school_year_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('school_books');
    }
};
