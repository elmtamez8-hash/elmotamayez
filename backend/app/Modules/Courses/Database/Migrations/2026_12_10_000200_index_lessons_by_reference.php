<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Opening an exam (`ExamController::show`), starting or resuming one
 * (`StartAttempt`) and saving an assignment find the lesson that places it with
 * `Lesson::referencing()` — `type` and `reference_id`, and no workspace. The only
 * index carrying those columns, `lessons_reference_index`, leads with
 * `workspace_id`, so each of those reads walked the whole `lessons` table, on
 * the requests a student's take page makes on every load.
 *
 * `reference_id` first: it is the selective column. The queries are unchanged.
 * Hand-named, well under MySQL's 64 characters.
 */
return new class extends Migration
{
    private const INDEX = 'lessons_reference_type_index';

    public function up(): void
    {
        if (Schema::hasIndex('lessons', self::INDEX)) {
            return;
        }

        Schema::table('lessons', function (Blueprint $table): void {
            $table->index(['reference_id', 'type'], self::INDEX);
        });
    }

    public function down(): void
    {
        if (! Schema::hasIndex('lessons', self::INDEX)) {
            return;
        }

        Schema::table('lessons', fn (Blueprint $table) => $table->dropIndex(self::INDEX));
    }
};
