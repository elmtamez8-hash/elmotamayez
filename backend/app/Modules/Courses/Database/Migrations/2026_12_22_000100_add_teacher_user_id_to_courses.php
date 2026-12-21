<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Spec 043 — whose course this is: ONE teacher, stored (research R1).
|
| NULL = «بلا مدرس»: only the owner acts on it, and `Course::teacherUser()`
| answers the owner. Never the owner's id for «unknown» — the owner's own
| courses and the unassigned ones must stay apart, and an owner's assistant
| would inherit every unclear course.
|
| The FK column LEADS the index, so MySQL backs the foreign key with this one
| index instead of adding a silent second one; it also serves the scope read
| (`teacher_user_id IN … AND workspace_id = ?`) and the owner's `IS NULL` list.
| No delete action: users are never deleted, and a departure is the listener's.
|
| ⚠️ NOT in `$fillable` — an access right with four writers, all `forceFill`:
| `CreateCourse`, `TransferCourse`, `HandOverLeaversCourses`, the backfill.
*/
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('courses', 'teacher_user_id')) {
            return;
        }

        Schema::table('courses', function (Blueprint $table) {
            $table->unsignedBigInteger('teacher_user_id')->nullable()->after('teacher_profile_id');
            $table->index(['teacher_user_id', 'workspace_id'], 'courses_teacher_user_workspace_index');
            $table->foreign('teacher_user_id', 'courses_teacher_user_id_foreign')->references('id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::table('courses', function (Blueprint $table) {
            $table->dropForeign('courses_teacher_user_id_foreign');
        });
        Schema::table('courses', function (Blueprint $table) {
            $table->dropIndex('courses_teacher_user_workspace_index');
        });
        Schema::table('courses', function (Blueprint $table) {
            $table->dropColumn('teacher_user_id');
        });
    }
};
