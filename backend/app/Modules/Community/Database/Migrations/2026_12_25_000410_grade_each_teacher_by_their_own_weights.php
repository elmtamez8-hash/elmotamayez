<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each teacher of an academy weighs their own students, and the report card
 * carries one segment per teacher. `teacher_user_id = 0` is the academy's own
 * scheme — a sentinel, because NULL never collides inside a unique index.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grading_schemes', function (Blueprint $table): void {
            $table->unsignedBigInteger('teacher_user_id')->default(0);
        });
        Schema::table('grading_schemes', fn (Blueprint $table) => $table->unique(
            ['workspace_id', 'teacher_user_id', 'course_id', 'period_start', 'period_end'],
            'grading_schemes_teacher_period_unique',
        ));
        Schema::table('grading_schemes', fn (Blueprint $table) => $table->dropUnique('grading_schemes_period_unique'));

        Schema::table('report_card_segments', fn (Blueprint $table) => $table->unique(
            ['report_card_id', 'workspace_id', 'teacher_user_id'],
            'report_card_segments_teacher_unique',
        ));
        Schema::table('report_card_segments', fn (Blueprint $table) => $table->dropUnique('report_card_segments_unique'));
    }

    public function down(): void
    {
        Schema::table('report_card_segments', fn (Blueprint $table) => $table->unique(['report_card_id', 'workspace_id'], 'report_card_segments_unique'));
        Schema::table('report_card_segments', fn (Blueprint $table) => $table->dropUnique('report_card_segments_teacher_unique'));

        Schema::table('grading_schemes', fn (Blueprint $table) => $table->unique(
            ['workspace_id', 'course_id', 'period_start', 'period_end'],
            'grading_schemes_period_unique',
        ));
        Schema::table('grading_schemes', fn (Blueprint $table) => $table->dropUnique('grading_schemes_teacher_period_unique'));
        Schema::table('grading_schemes', fn (Blueprint $table) => $table->dropColumn('teacher_user_id'));
    }
};
