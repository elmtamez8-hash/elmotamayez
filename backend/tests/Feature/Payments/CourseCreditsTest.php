<?php

declare(strict_types=1);

use App\Modules\Payments\Enums\BillingMode;
use App\Modules\Payments\Enums\CreditSessionType;
use App\Modules\Payments\Enums\ZeroBalanceBehavior;
use App\Modules\Payments\Models\CreditBalance;
use App\Modules\Payments\Support\CourseCredits;
use App\Modules\Payments\Support\CreditLedger;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Spec 044 — a student's rows in one course are judged together.
*/

/** @param array<string, int|array{0: int, 1: int}> $rows type => remaining, or [remaining, held] */
function courseCredits(array $rows): CourseCredits
{
    return new CourseCredits(new EloquentCollection(collect($rows)->map(function (int|array $row, string $type): CreditBalance {
        [$remaining, $held] = is_array($row) ? $row : [$row, 0];

        return (new CreditBalance)->forceFill([
            'session_type' => $type,
            'remaining_credits' => $remaining,
            'held_credits' => $held,
        ]);
    })->values()->all()));
}

const BLOCK = ZeroBalanceBehavior::Block;

it('pays for a lesson from its own type or from the old credit, never from the other type', function (): void {
    $group = CreditSessionType::Group;
    $individual = CreditSessionType::Individual;

    expect(courseCredits(['group' => 8])->isBlocked($group, 0, BLOCK))->toBeFalse()
        ->and(courseCredits(['group' => 8])->isBlocked($individual, 0, BLOCK))->toBeTrue()
        ->and(courseCredits(['any' => 5])->isBlocked($group, 0, BLOCK))->toBeFalse()
        ->and(courseCredits(['any' => 5])->isBlocked($individual, 0, BLOCK))->toBeFalse()
        ->and(courseCredits(['any' => 5, 'group' => 8])->availableFor($group))->toBe(13)
        ->and(courseCredits(['any' => 5, 'group' => 8])->availableFor($individual))->toBe(5);
});

it('does not call a course withheld because one of its rows ran out', function (): void {
    expect(courseCredits(['any' => 0, 'group' => 8])->isBlocked(null, 0, BLOCK))->toBeFalse()
        ->and(courseCredits(['any' => 0, 'group' => 0])->isBlocked(null, 0, BLOCK))->toBeTrue();
});

it('lets a student in on a last credit that is frozen, and does not let them book with it', function (string $type): void {
    $credits = courseCredits([$type => [1, 1]]);

    expect($credits->isBlocked(CreditSessionType::Group, 0, BLOCK))->toBeFalse()
        ->and($credits->availableFor(CreditSessionType::Group))->toBe(0);
})->with(['any', 'group']);

it('counts one ceiling over every row', function (): void {
    // Ceiling 2, one owed on each side: used up.
    $credits = courseCredits(['group' => -1, 'individual' => -1]);

    expect($credits->isBlocked(CreditSessionType::Group, -2, BLOCK))->toBeTrue()
        ->and($credits->isBlocked(CreditSessionType::Group, -3, BLOCK))->toBeFalse();
});

it('asks for enough to clear the old debt as well', function (): void {
    expect(courseCredits(['any' => -3])->creditsNeededFor(CreditSessionType::Group, 0))->toBe(4)
        ->and(courseCredits(['any' => 0])->creditsNeededFor(CreditSessionType::Group, 0))->toBe(1)
        // The other type's debt is not this purchase's to pay.
        ->and(courseCredits(['individual' => -3])->creditsNeededFor(CreditSessionType::Group, 0))->toBe(1);
});

it('quotes a number that really does lift the refusal, and no smaller one does', function (): void {
    foreach ([0, -1, -3] as $floor) {
        foreach (range(-4, 0) as $any) {
            foreach (range(-4, 0) as $group) {
                foreach (range(-4, 0) as $individual) {
                    $before = courseCredits(compact('any', 'group', 'individual'));

                    if (! $before->isBlocked(CreditSessionType::Group, $floor, BLOCK)) {
                        continue;
                    }

                    // A purchase pays the old debt first, then its own row.
                    $buy = function (int $credits) use ($any, $group, $individual): CourseCredits {
                        $group += $credits;
                        $paid = min(-$any, max(0, $group));

                        return courseCredits(['any' => $any + $paid, 'group' => $group - $paid, 'individual' => $individual]);
                    };

                    $needed = $before->creditsNeededFor(CreditSessionType::Group, $floor);

                    expect($buy($needed)->isBlocked(CreditSessionType::Group, $floor, BLOCK))->toBeFalse()
                        ->and($needed === 1 || $buy($needed - 1)->isBlocked(CreditSessionType::Group, $floor, BLOCK))->toBeTrue();
                }
            }
        }
    }
});

it('answers exactly what the ledger answers for a student who only holds old credit', function (): void {
    $ledger = app(CreditLedger::class);

    foreach (ZeroBalanceBehavior::cases() as $behavior) {
        foreach ([0, 1, 3] as $ceiling) {
            foreach (range(-5, 3) as $remaining) {
                $credits = courseCredits(['any' => $remaining]);
                $row = $credits->rows->first()->forceFill(['credit_limit_credits' => $ceiling]);
                $floor = $ledger->floorFor($row, BillingMode::Hybrid, consentCurrent: true);

                foreach ([null, ...CreditSessionType::cases()] as $type) {
                    expect($credits->isBlocked($type, $floor, $behavior))->toBe($ledger->isBlocked($row, $floor, $behavior));
                }
            }
        }
    }
});

it('gives every existing balance the old type and one row per type', function (): void {
    [$workspace] = $this->createWorkspaceWithOwner();
    $student = $this->addWorkspaceMember($workspace, 'student');
    $balance = billingBalance($workspace, $student);

    expect($balance->fresh()->session_type)->toBe(CreditSessionType::Any)
        ->and(Schema::hasIndex('credit_balances', 'credit_balances_student_credit_account_id_course_id_unique'))->toBeFalse();

    foreach (Schema::getIndexes('credit_balances') as $index) {
        expect(strlen($index['name']))->toBeLessThanOrEqual(64);
    }

    $typed = $balance->replicate(['uuid'])->forceFill(['session_type' => 'group']);
    $typed->save();

    expect(fn () => $balance->replicate(['uuid'])->forceFill(['session_type' => 'group'])->save())
        ->toThrow(UniqueConstraintViolationException::class);

    // A typed row cannot be folded back into the old shape.
    $migration = require app_path('Modules/Payments/Database/Migrations/2026_12_23_001000_add_session_type_to_credit_balances.php');
    expect(fn () => $migration->down())->toThrow(RuntimeException::class);

    // Running it again after a half-finished deploy changes nothing.
    $migration->up();
    expect(DB::table('credit_balances')->count())->toBe(2);
});
