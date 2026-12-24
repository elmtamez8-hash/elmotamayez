<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Courses\Models\Course;
use App\Modules\Payments\Support\CreditAccounts;
use App\Modules\Payments\Support\EloquentSessionCreditHolds;
use Illuminate\Support\Facades\Schema;

/*
| Booking a seat and the booking refusal check both read a student's balance by
| `(course_id, student_user_id)` with no workspace and no account id. Every
| existing `credit_balances` index starts with one of those two, so each read was
| a full table scan — one row per student per course across the platform.
*/

it('reads a student\'s balance in a course through an index, never a table scan', function (): void {
    [$workspace, $owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($workspace, $owner);
    $course = Course::factory()->create(['workspace_id' => $workspace->getKey(), 'created_by' => $owner->getKey()]);
    $student = User::factory()->create();

    $plans = sqlitePlansOn('credit_balances', function () use ($student, $course): void {
        app(CreditAccounts::class)->creditsFor($student, (int) $course->getKey());
        app(EloquentSessionCreditHolds::class)->availableFor($student, (int) $course->getKey());
    });

    expect($plans)->toHaveCount(2);

    foreach ($plans as $plan) {
        expect($plan)->toContain('USING INDEX credit_balances_student_course_index')
            ->not->toContain('SCAN credit_balances');
    }
});

it('drops the index on rollback and adds it back on migrate, idempotently', function (): void {
    $migration = require app_path('Modules/Payments/Database/Migrations/2026_12_10_000100_index_credit_balances_by_student_course.php');

    expect(Schema::hasIndex('credit_balances', 'credit_balances_student_course_index'))->toBeTrue();

    $migration->down();
    $migration->down();
    expect(Schema::hasIndex('credit_balances', 'credit_balances_student_course_index'))->toBeFalse();

    $migration->up();
    $migration->up();
    expect(Schema::hasIndex('credit_balances', 'credit_balances_student_course_index'))->toBeTrue();
});
