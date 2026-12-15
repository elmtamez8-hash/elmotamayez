<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 041 · FR-001/FR-023ب — the student's school and the track inside their year.
 *
 * Two columns on the student's own table (`identity.md`: «anything true of one
 * role gets its own table», and this is that table for a student), with NO
 * foreign key — the `region_id` pattern: `schools` and `school_year_tracks`
 * belong to other modules and are never deleted, only hidden.
 *
 * ⚠️ `nullable`, THOUGH A QATARI STUDENT MUST NAME ONE. Every account that
 * already exists was created before the question was asked; NULL means «not
 * chosen yet» and the dashboard card asks for it (US4).
 *
 * ⚠️ AND BOTH COLUMNS GO IN `StudentProfile::$fillable` IN THE SAME CHANGE —
 * spec 013 shipped three columns on THIS table that mass assignment discarded in
 * silence.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('student_profiles', function (Blueprint $table): void {
            // Indexed: the suggestion approval links students by it, and the
            // personal-data walk reads it.
            $table->unsignedBigInteger('school_id')->nullable()->index();
            $table->unsignedBigInteger('school_year_track_id')->nullable();
        });
    }

    /**
     * ⚠️ THE INDEX IS DROPPED FIRST, IN ITS OWN STATEMENT — SQLite's native
     * `ALTER TABLE … DROP COLUMN` refuses an indexed column, and MySQL would
     * never say so.
     */
    public function down(): void
    {
        Schema::table('student_profiles', function (Blueprint $table): void {
            $table->dropIndex(['school_id']);
        });

        Schema::table('student_profiles', function (Blueprint $table): void {
            $table->dropColumn(['school_id', 'school_year_track_id']);
        });
    }
};
