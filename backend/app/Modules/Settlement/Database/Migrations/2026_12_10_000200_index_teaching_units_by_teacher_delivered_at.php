<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `teaching_units (workspace_id, teacher_profile_id, delivered_at)` — the
 * teacher's earnings list.
 *
 * `GET /settlement/units` pages one teacher's units in one workspace by
 * `delivered_at DESC`. `teaching_units_statement_index` matches the two
 * equalities but continues with the period and the status, so every page sorted
 * the teacher's whole unit history — one row per seat taught, closed periods
 * included. Ending in `delivered_at` lets the page stop at its fifty rows.
 *
 * Named by hand, under MySQL's 64-character identifier limit
 * (`SchemaIdentifierLengthTest`); guarded by `hasIndex()` both ways.
 */
return new class extends Migration
{
    private const INDEX = 'teaching_units_teacher_delivered_index';

    public function up(): void
    {
        if (! Schema::hasIndex('teaching_units', self::INDEX)) {
            Schema::table('teaching_units', fn (Blueprint $table) => $table->index(
                ['workspace_id', 'teacher_profile_id', 'delivered_at'],
                self::INDEX,
            ));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('teaching_units', self::INDEX)) {
            Schema::table('teaching_units', fn (Blueprint $table) => $table->dropIndex(self::INDEX));
        }
    }
};
