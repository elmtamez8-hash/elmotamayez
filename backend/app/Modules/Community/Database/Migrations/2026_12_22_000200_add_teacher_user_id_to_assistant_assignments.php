<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Spec 043 — an assistant works for ONE teacher (owner decision 2026-12-21).
| NULL = paused: the staff scope answers `[]` (research R2).
|
| No foreign key: this table declares none (see its create migration), and the
| unique `(workspace_id, assistant_user_id)` stays — one teacher per assistant
| for now; a many-teacher future replaces this column behind the same directory.
| The column leads its index for the staff-side read `WHERE teacher_user_id = ?`.
*/
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('assistant_assignments', 'teacher_user_id')) {
            return;
        }

        Schema::table('assistant_assignments', function (Blueprint $table) {
            $table->unsignedBigInteger('teacher_user_id')->nullable()->after('assistant_user_id');
            $table->index(['teacher_user_id', 'workspace_id'], 'assistant_assignments_teacher_workspace_index');
        });
    }

    public function down(): void
    {
        Schema::table('assistant_assignments', function (Blueprint $table) {
            $table->dropIndex('assistant_assignments_teacher_workspace_index');
        });
        Schema::table('assistant_assignments', function (Blueprint $table) {
            $table->dropColumn('teacher_user_id');
        });
    }
};
