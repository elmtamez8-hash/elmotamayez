<?php

declare(strict_types=1);

use App\Modules\Courses\Support\BackfillCourseTeachers;
use Illuminate\Database\Migrations\Migration;

// Spec 043, T035 — a course the OLD code created during batch A's deploy window
// was stored without a teacher. Rule 1 only («the creator teaches now»): the
// profile rule already ran, and a row it left NULL is the owner's to place.
return new class extends Migration
{
    public function up(): void
    {
        app(BackfillCourseTeachers::class)(creatorRuleOnly: true);
    }

    public function down(): void {}
};
