<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 041 · FR-024/FR-025أ — the schools a teacher says they teach at.
 *
 * Kind (أ), owned by the teacher: read by them alone and never on the public
 * profile. `teacher_profiles` uses `BelongsToWorkspace`, so every read of the
 * profile behind this table declares `withoutWorkspaceScope()` with a comment
 * (`BookShelf::teacherProfileOf()`).
 *
 * Both sides cascade (A8): the pair means nothing once either end is gone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_teacher', function (Blueprint $table): void {
            $table->foreignId('teacher_profile_id')->constrained('teacher_profiles')->cascadeOnDelete();
            $table->foreignId('school_id')->constrained('schools')->cascadeOnDelete();

            $table->primary(['teacher_profile_id', 'school_id']);
            $table->index('school_id', 'school_teacher_school_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('school_teacher');
    }
};
