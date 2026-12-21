<?php

declare(strict_types=1);

use App\Modules\Courses\Support\BackfillCourseTeachers;
use Illuminate\Database\Migrations\Migration;

// Spec 043, FR-020 — the rule lives in the invokable, which is tested with fixtures.
return new class extends Migration
{
    public function up(): void
    {
        app(BackfillCourseTeachers::class)();
    }

    public function down(): void
    {
        // The column's own migration drops it.
    }
};
