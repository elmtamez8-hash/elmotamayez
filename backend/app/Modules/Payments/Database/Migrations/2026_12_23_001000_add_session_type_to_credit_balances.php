<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 044 — one balance row per lesson type. Every existing row is `any`.
 *
 * Each step is guarded: MySQL DDL is not transactional, so a run that stops
 * half-way must be able to run again. The new index is hand-named (Laravel's own
 * name is 71 characters, MySQL allows 64) and exists before the old one goes, so
 * the table is never without a unique key.
 */
return new class extends Migration
{
    private const OLD = 'credit_balances_student_credit_account_id_course_id_unique';

    private const NEW = 'credit_balances_account_course_type_unique';

    public function up(): void
    {
        if (! Schema::hasColumn('credit_balances', 'session_type')) {
            Schema::table('credit_balances', function (Blueprint $table): void {
                $table->string('session_type', 16)->default('any')->after('course_id');
            });
        }

        if (! Schema::hasIndex('credit_balances', self::NEW)) {
            Schema::table('credit_balances', function (Blueprint $table): void {
                $table->unique(['student_credit_account_id', 'course_id', 'session_type'], self::NEW);
            });
        }

        if (Schema::hasIndex('credit_balances', self::OLD)) {
            Schema::table('credit_balances', fn (Blueprint $table) => $table->dropUnique(self::OLD));
        }
    }

    public function down(): void
    {
        // Merging typed rows back would make every one of them spendable on both
        // kinds of lesson, so that is refused rather than done quietly.
        if (Schema::hasColumn('credit_balances', 'session_type')
            && DB::table('credit_balances')->where('session_type', '!=', 'any')->exists()) {
            throw new RuntimeException('credit_balances holds typed rows; this migration cannot be rolled back.');
        }

        if (! Schema::hasIndex('credit_balances', self::OLD)) {
            Schema::table('credit_balances', fn (Blueprint $table) => $table->unique(
                ['student_credit_account_id', 'course_id'],
                self::OLD,
            ));
        }

        if (Schema::hasIndex('credit_balances', self::NEW)) {
            Schema::table('credit_balances', fn (Blueprint $table) => $table->dropUnique(self::NEW));
        }

        if (Schema::hasColumn('credit_balances', 'session_type')) {
            Schema::table('credit_balances', fn (Blueprint $table) => $table->dropColumn('session_type'));
        }
    }
};
