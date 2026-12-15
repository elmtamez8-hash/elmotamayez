<?php

declare(strict_types=1);

use App\Modules\Assessments\Actions\CloseTimedOutAttempts;
use Illuminate\Support\Facades\Schema;

/*
| The every-minute exam-timer sweep (`CloseTimedOutAttempts`) asks for open timed
| sittings across EVERY workspace. Each index on `exam_attempts` that carries
| `status` starts with `workspace_id`, so without its own index the sweep read the
| whole table — practice attempts and abandoned sittings included — 1,440 times a
| day. `exam_attempts_timer_sweep_index` starts with the sweep's own equalities.
*/

it('reaches the open timed sittings through the timer-sweep index, never a table scan', function (): void {
    $plans = sqlitePlansOn('exam_attempts', fn () => app(CloseTimedOutAttempts::class)->handle());

    expect($plans)->not->toBeEmpty();

    foreach ($plans as $plan) {
        expect($plan)->toContain('USING INDEX exam_attempts_timer_sweep_index')
            ->not->toContain('SCAN exam_attempts');
    }
});

it('drops the index on rollback and adds it back on migrate, idempotently', function (): void {
    $migration = require app_path('Modules/Assessments/Database/Migrations/2026_12_10_000100_index_exam_attempts_for_timer_sweep.php');

    expect(Schema::hasIndex('exam_attempts', 'exam_attempts_timer_sweep_index'))->toBeTrue();

    $migration->down();
    $migration->down();
    expect(Schema::hasIndex('exam_attempts', 'exam_attempts_timer_sweep_index'))->toBeFalse();

    $migration->up();
    $migration->up();
    expect(Schema::hasIndex('exam_attempts', 'exam_attempts_timer_sweep_index'))->toBeTrue();
});
