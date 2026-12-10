<?php

declare(strict_types=1);

namespace App\Modules\Gamification\Jobs;

use App\Modules\Gamification\Support\GamificationSettings;
use App\Shared\Traits\RunsAlone;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

/**
 * Retention on the derived table (FR-026 · NFR-010).
 *
 * Safe to be blunt about, because the table is DERIVED: anything deleted here can
 * be rebuilt from the ledger by one command. That is the same property that made
 * an indexed table an acceptable answer to a question that looked like it wanted
 * a sorted set.
 *
 * ⚠️ IT PRUNES BY `created_at`, NOT BY PARSING `period_key`. A period key is a
 * string this module composes; deriving a date from it in SQL would be a second
 * implementation of the calendar, in the one place nobody would think to look
 * when the week boundary moves. `leaderboard_entries_created_at_index` serves the
 * search — `index(period_key)` cannot, since the statement never names a period.
 *
 * It deletes a bounded batch of ids at a time rather than in one statement, so a
 * week's worth of expired boards never holds its locks across the table that
 * every board read and the hourly rollup are using.
 */
class PruneOldLeaderboardsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RunsAlone, SerializesModels;

    /**
     * Rows per delete. A property with a default rather than a promoted one, so a
     * copy queued before this change unserialises with the default.
     */
    private int $chunk = 5000;

    public function __construct(?int $chunk = null)
    {
        $this->chunk = $chunk ?? $this->chunk;
        $this->onQueue('maintenance');
    }

    public function handle(GamificationSettings $settings): int
    {
        $cutoff = now()->subDays($settings->leaderboardRetentionDays());

        $deleted = 0;

        do {
            $ids = DB::table('leaderboard_entries')
                ->where('created_at', '<', $cutoff)
                ->limit($this->chunk)
                ->pluck('id');

            $deleted += $ids->isEmpty() ? 0 : DB::table('leaderboard_entries')->whereIn('id', $ids)->delete();
        } while ($ids->count() === $this->chunk);

        return $deleted;
    }
}
