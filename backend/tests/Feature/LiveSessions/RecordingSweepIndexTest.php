<?php

declare(strict_types=1);

use App\Modules\LiveSessions\Jobs\RetryPendingRecordingsJob;
use Illuminate\Support\Facades\Schema;

/*
| `RetryPendingRecordingsJob` runs every fifteen minutes, platform-wide, and its
| failure-alert count asks `recording_status = failed AND room_closed_at >= now
| - N hours`. Neither column was indexed, so the count read the whole of
| `class_sessions`; `class_sessions_room_closed_at_index` bounds it to the window.
|
| The sweep beside it is bounded by the same column, but SQLite (no statistics)
| keeps starting it from `(status, ends_at)`, so it is not asserted here — this
| file proves the alert, and makes no claim about which index MySQL picks.
*/

it('bounds the recording failure-alert count by the room-closed index, never a table scan', function (): void {
    $plans = sqlitePlansOn('class_sessions', fn () => app()->call([new RetryPendingRecordingsJob, 'handle']));

    $alert = array_values(array_filter($plans, fn (string $plan): bool => ! str_contains($plan, 'ORDER BY')));

    // The sweep's chunk (ordered by id) and the alert's count.
    expect($plans)->toHaveCount(2)
        ->and($alert)->toHaveCount(1)
        ->and($alert[0])->toContain('SEARCH class_sessions USING INDEX class_sessions_room_closed_at_index')
        ->and($alert[0])->not->toContain('SCAN class_sessions');
});

it('drops the index on rollback and adds it back on migrate, idempotently', function (): void {
    $migration = require app_path('Modules/LiveSessions/Database/Migrations/2026_12_10_000100_index_class_sessions_by_room_closed_at.php');

    expect(Schema::hasIndex('class_sessions', 'class_sessions_room_closed_at_index'))->toBeTrue();

    $migration->down();
    $migration->down();
    expect(Schema::hasIndex('class_sessions', 'class_sessions_room_closed_at_index'))->toBeFalse();

    $migration->up();
    $migration->up();
    expect(Schema::hasIndex('class_sessions', 'class_sessions_room_closed_at_index'))->toBeTrue();
});
