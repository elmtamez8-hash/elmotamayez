<?php

declare(strict_types=1);

use App\Modules\Community\Support\BackfillConversationTeachers;
use Illuminate\Database\Migrations\Migration;

/** Threads the previous release wrote while the split was being deployed (spec 043). */
return new class extends Migration
{
    public function up(): void
    {
        app(BackfillConversationTeachers::class)();
    }

    public function down(): void {}
};
