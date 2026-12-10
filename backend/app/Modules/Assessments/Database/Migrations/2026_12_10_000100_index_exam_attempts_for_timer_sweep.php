<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `CloseTimedOutAttempts` runs every minute across EVERY workspace and asks for
 * open, official, clock-enforced sittings started over a minute ago. Every index
 * on `exam_attempts` that carries `status` starts with `workspace_id`, which the
 * sweep does not name, so each run walked the whole table — practice attempts
 * and sittings abandoned for ever included — to find the few students mid-exam.
 *
 * The three equalities come first because abandoned practice and untimed legacy
 * attempts stay `in_progress` for ever; `started_at` is the range after them.
 * The query is unchanged. Hand-named, well under MySQL's 64 characters.
 */
return new class extends Migration
{
    private const INDEX = 'exam_attempts_timer_sweep_index';

    public function up(): void
    {
        if (Schema::hasIndex('exam_attempts', self::INDEX)) {
            return;
        }

        Schema::table('exam_attempts', function (Blueprint $table): void {
            $table->index(['status', 'is_practice', 'clock_enforced', 'started_at'], self::INDEX);
        });
    }

    public function down(): void
    {
        if (! Schema::hasIndex('exam_attempts', self::INDEX)) {
            return;
        }

        Schema::table('exam_attempts', fn (Blueprint $table) => $table->dropIndex(self::INDEX));
    }
};
