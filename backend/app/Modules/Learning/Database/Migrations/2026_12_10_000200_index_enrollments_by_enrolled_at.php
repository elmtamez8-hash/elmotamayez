<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `enrollments (enrolled_at)` — the platform-wide `/admin/enrollments` list.
 *
 * The list drops the workspace scope and opens sorted by `enrolled_at DESC`
 * with no filter, and nothing indexed the column, so every load sorted every
 * enrolment on the platform to show one page.
 *
 * Named by hand, under MySQL's 64-character identifier limit
 * (`SchemaIdentifierLengthTest`); guarded by `hasIndex()` both ways.
 */
return new class extends Migration
{
    private const INDEX = 'enrollments_enrolled_at_index';

    public function up(): void
    {
        if (! Schema::hasIndex('enrollments', self::INDEX)) {
            Schema::table('enrollments', fn (Blueprint $table) => $table->index(['enrolled_at'], self::INDEX));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('enrollments', self::INDEX)) {
            Schema::table('enrollments', fn (Blueprint $table) => $table->dropIndex(self::INDEX));
        }
    }
};
