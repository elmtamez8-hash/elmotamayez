<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `RetryPendingRecordingsJob` runs every fifteen minutes, platform-wide, and both
 * of its reads — the sweep and the failure-alert count — are bounded by
 * `room_closed_at >= now - N hours`. Nothing indexed that column: the sweep could
 * only start from `(status, ends_at)`, which matches every completed session
 * ever taught, and the alert count read the whole of `class_sessions`. This
 * bounds both to the last two days of closed rooms.
 *
 * One column, not `(recording_status, room_closed_at)`: the sweep ORs over
 * `recording_status`, so only the alert could use that. The queries (and the
 * sweep's `chunkById`) are unchanged. Hand-named, well under MySQL's 64.
 */
return new class extends Migration
{
    private const INDEX = 'class_sessions_room_closed_at_index';

    public function up(): void
    {
        if (Schema::hasIndex('class_sessions', self::INDEX)) {
            return;
        }

        Schema::table('class_sessions', function (Blueprint $table): void {
            $table->index('room_closed_at', self::INDEX);
        });
    }

    public function down(): void
    {
        if (! Schema::hasIndex('class_sessions', self::INDEX)) {
            return;
        }

        Schema::table('class_sessions', fn (Blueprint $table) => $table->dropIndex(self::INDEX));
    }
};
