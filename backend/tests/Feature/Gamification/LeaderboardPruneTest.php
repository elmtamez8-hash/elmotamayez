<?php

declare(strict_types=1);

use App\Modules\Gamification\Jobs\PruneOldLeaderboardsJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
| The nightly retention sweep on `leaderboard_entries` deletes by `created_at`,
| which nothing indexed, in one DELETE over the table every board read hits. It
| finds the expired rows through `leaderboard_entries_created_at_index` and
| removes them a bounded batch at a time, by id.
*/

function leaderboardRow(int $user, string $period, DateTimeInterface $createdAt): void
{
    DB::table('leaderboard_entries')->insert([
        'uuid' => (string) Str::uuid(),
        'scope_key' => 'platform',
        'period_key' => $period,
        'user_id' => $user,
        'points' => 10,
        'created_at' => $createdAt,
        'updated_at' => $createdAt,
    ]);
}

beforeEach(function (): void {
    foreach (range(1, 5) as $user) {
        leaderboardRow($user, 'w:2026-W01', now()->subDays(400));
    }

    foreach (range(1, 2) as $user) {
        leaderboardRow($user, 'w:2026-W49', now()->subDays(3));
    }
});

it('deletes every expired row in bounded batches and keeps the recent ones', function (): void {
    $deleted = app()->call([new PruneOldLeaderboardsJob(chunk: 2), 'handle']);

    expect($deleted)->toBe(5)
        ->and(DB::table('leaderboard_entries')->pluck('period_key')->unique()->values()->all())->toBe(['w:2026-W49'])
        ->and(DB::table('leaderboard_entries')->count())->toBe(2);
});

it('finds the expired rows through the created_at index, never a table scan', function (): void {
    $plans = sqlitePlansOn('leaderboard_entries', fn () => app()->call([new PruneOldLeaderboardsJob, 'handle']));

    expect($plans)->not->toBeEmpty();

    foreach ($plans as $plan) {
        expect($plan)->toContain('USING COVERING INDEX leaderboard_entries_created_at_index')
            ->not->toContain('SCAN leaderboard_entries');
    }
});

it('drops the index on rollback and adds it back on migrate, idempotently', function (): void {
    $migration = require app_path('Modules/Gamification/Database/Migrations/2026_12_10_000200_index_leaderboard_entries_by_created_at.php');

    expect(Schema::hasIndex('leaderboard_entries', 'leaderboard_entries_created_at_index'))->toBeTrue();

    $migration->down();
    $migration->down();
    expect(Schema::hasIndex('leaderboard_entries', 'leaderboard_entries_created_at_index'))->toBeFalse();

    $migration->up();
    $migration->up();
    expect(Schema::hasIndex('leaderboard_entries', 'leaderboard_entries_created_at_index'))->toBeTrue();
});
