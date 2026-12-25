<?php

declare(strict_types=1);

use App\Modules\Community\Support\BackfillConversationTeachers;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One private thread per (student, teacher) instead of one per academy (spec 043,
 * FR-012a). Every step is guarded: MySQL commits each one, so a failed run
 * resumes where it stopped.
 */
return new class extends Migration
{
    private const NEW = 'conversations_ws_student_teacher_unique';

    private const OLD = 'conversations_workspace_id_student_user_id_unique';

    public function up(): void
    {
        if (! Schema::hasColumn('conversations', 'teacher_user_id')) {
            Schema::table('conversations', function (Blueprint $table): void {
                $table->unsignedBigInteger('teacher_user_id')->nullable();
            });
        }

        app(BackfillConversationTeachers::class)();

        if (! Schema::hasIndex('conversations', self::NEW)) {
            Schema::table('conversations', fn (Blueprint $table) => $table->unique(
                ['workspace_id', 'student_user_id', 'teacher_user_id'],
                self::NEW,
            ));
        }

        if (Schema::hasIndex('conversations', self::OLD)) {
            Schema::table('conversations', fn (Blueprint $table) => $table->dropUnique(self::OLD));
        }
    }

    public function down(): void
    {
        Schema::table('conversations', fn (Blueprint $table) => $table->unique(['workspace_id', 'student_user_id'], self::OLD));
        Schema::table('conversations', fn (Blueprint $table) => $table->dropUnique(self::NEW));
        Schema::table('conversations', fn (Blueprint $table) => $table->dropColumn('teacher_user_id'));
    }
};
