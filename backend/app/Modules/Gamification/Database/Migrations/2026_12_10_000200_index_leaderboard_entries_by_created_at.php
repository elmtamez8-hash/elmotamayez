<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `leaderboard_entries (created_at)` — the nightly retention sweep.
 *
 * `PruneOldLeaderboardsJob` deletes by `created_at < cutoff` and nothing indexed
 * the column (the `period_key` index cannot serve a statement that never names
 * the period), so the sweep read the whole table every night — the table every
 * board read and every chat rank stamp hits.
 *
 * Named by hand, under MySQL's 64-character identifier limit
 * (`SchemaIdentifierLengthTest`); guarded by `hasIndex()` both ways.
 */
return new class extends Migration
{
    private const INDEX = 'leaderboard_entries_created_at_index';

    public function up(): void
    {
        if (! Schema::hasIndex('leaderboard_entries', self::INDEX)) {
            Schema::table('leaderboard_entries', fn (Blueprint $table) => $table->index(['created_at'], self::INDEX));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('leaderboard_entries', self::INDEX)) {
            Schema::table('leaderboard_entries', fn (Blueprint $table) => $table->dropIndex(self::INDEX));
        }
    }
};
