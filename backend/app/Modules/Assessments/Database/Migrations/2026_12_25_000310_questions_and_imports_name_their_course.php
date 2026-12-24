<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A teacher's file covers a whole course, so a question hangs off the COURSE and
 * its lesson is optional (owner decision 2026-12-25). Null: the owner's shared bank.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Spelled out, not looped: Larastan types the models from these lines.
        if (! Schema::hasColumn('questions', 'course_id')) {
            Schema::table('questions', function (Blueprint $table): void {
                $table->unsignedBigInteger('course_id')->nullable()->index();
            });
        }

        if (! Schema::hasColumn('question_imports', 'course_id')) {
            Schema::table('question_imports', function (Blueprint $table): void {
                $table->unsignedBigInteger('course_id')->nullable()->index();
            });
        }

        DB::table('questions')
            ->whereNotNull('lesson_id')
            ->whereNull('course_id')
            ->update(['course_id' => DB::raw('(SELECT lessons.course_id FROM lessons WHERE lessons.id = questions.lesson_id)')]);
    }

    public function down(): void
    {
        foreach (['questions', 'question_imports'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropIndex($name.'_course_id_index'));
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('course_id'));
        }
    }
};
