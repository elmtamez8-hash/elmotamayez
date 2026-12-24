<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| The course's join link (owner decision 2026-12-24) — how a teacher brings
| students into a FREE PRIVATE course, which has no public page to enrol from.
|
| ONE COLUMN, so «one live link per course» holds by construction: renewing is
| an UPDATE that kills the old link. Null = no link.
|
| Stored as itself, not hashed: the teacher copies it again on any day. It is in
| `Course::$hidden` and not in `$fillable` — `ManageCourseJoinLink` writes it.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('courses', function (Blueprint $table) {
            $table->string('join_token', 64)->nullable()->unique('courses_join_token_unique');
        });
    }

    public function down(): void
    {
        // The index first, in its own statement: SQLite refuses to drop a
        // column an index still names.
        Schema::table('courses', function (Blueprint $table) {
            $table->dropUnique('courses_join_token_unique');
        });

        Schema::table('courses', function (Blueprint $table) {
            $table->dropColumn('join_token');
        });
    }
};
