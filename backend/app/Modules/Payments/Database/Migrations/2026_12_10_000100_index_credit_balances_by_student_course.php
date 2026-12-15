<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Booking a seat (`EloquentSessionCreditHolds` → `CreditAccounts::existingBalanceFor()`)
 * and the booking refusal check (`availableFor()`) read a student's balance by
 * `(course_id, student_user_id)` — no workspace (it is declared
 * `withoutWorkspaceScope()`) and no account id. Every existing index starts with
 * `student_credit_account_id`, `workspace_id` or `negative_since`, so each read
 * was a full scan of one row per student per course across the platform.
 *
 * The student leads: a student holds balances in few courses, a course in many
 * students. The queries are unchanged. Hand-named, well under MySQL's 64.
 */
return new class extends Migration
{
    private const INDEX = 'credit_balances_student_course_index';

    public function up(): void
    {
        if (Schema::hasIndex('credit_balances', self::INDEX)) {
            return;
        }

        Schema::table('credit_balances', function (Blueprint $table): void {
            $table->index(['student_user_id', 'course_id'], self::INDEX);
        });
    }

    public function down(): void
    {
        if (! Schema::hasIndex('credit_balances', self::INDEX)) {
            return;
        }

        Schema::table('credit_balances', fn (Blueprint $table) => $table->dropIndex(self::INDEX));
    }
};
