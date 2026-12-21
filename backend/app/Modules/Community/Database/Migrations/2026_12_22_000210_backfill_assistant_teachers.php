<?php

declare(strict_types=1);

use App\Modules\Community\Support\BackfillAssistantTeachers;
use Illuminate\Database\Migrations\Migration;

// Spec 043, decision 2-ب — after the courses backfill (it reads `courses.teacher_user_id`).
return new class extends Migration
{
    public function up(): void
    {
        app(BackfillAssistantTeachers::class)();
    }

    public function down(): void
    {
        // The column's own migration drops it.
    }
};
