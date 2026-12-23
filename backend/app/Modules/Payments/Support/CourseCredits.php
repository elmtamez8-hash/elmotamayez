<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Enums\CreditSessionType;
use App\Modules\Payments\Enums\ZeroBalanceBehavior;
use App\Modules\Payments\Models\CreditBalance;
use Illuminate\Support\Collection;

/**
 * Every balance row one student holds in one course, judged TOGETHER (spec 044).
 *
 * A row that ran out says nothing by itself: the old credit reaches zero while
 * the new typed credit is full. So «withheld», «how many to buy» and «how many
 * can be booked» are asked here and never of a single row.
 *
 * ⚠️ TWO DIFFERENT NUMBERS, for the reason `CreditLedger::canCommit()` gives.
 * `isBlocked()` reads what is OWNED, because it is asked at the room's door and a
 * student whose last credit is frozen for this very lesson must get in.
 * `spendableFor()` reads what is FREE, because it is asked about a new booking.
 *
 * `$floor` is the course's one shared ceiling as a negative number or zero, from
 * `CreditLedger::floorFor()`.
 */
final class CourseCredits
{
    /** @param Collection<int, CreditBalance> $rows */
    public function __construct(public readonly Collection $rows) {}

    /** No row of ANY type: this student never held a balance here. */
    public function isEmpty(): bool
    {
        return $this->rows->isEmpty();
    }

    public function row(CreditSessionType $type): ?CreditBalance
    {
        return $this->rows->first(fn (CreditBalance $row): bool => $row->session_type === $type);
    }

    /** Free credits a new booking of this type may use: its own, then the old. */
    public function spendableFor(CreditSessionType $type): int
    {
        return array_sum(array_map(
            fn (CreditSessionType $usable): int => max(0, $this->free($usable)),
            $this->payersOf($type),
        ));
    }

    /**
     * May this student take no further lesson of this type — or, with no type, no
     * lesson at all.
     */
    public function isBlocked(?CreditSessionType $type, int $floor, ZeroBalanceBehavior $behavior): bool
    {
        foreach ($this->payersOf($type) as $payer) {
            if ($this->owned($payer) >= 1) {
                return false;
            }
        }

        $debt = $this->debt();

        if ($debt + 1 <= -$floor) {
            return false;
        }

        // Real deferral used up, or a debt that outlived its ceiling: the same
        // unconditional half `CreditLedger::isBlocked()` keeps.
        if ($floor < 0 || $debt > 0) {
            return true;
        }

        return $behavior->blocks();
    }

    /**
     * How many credits of this type to buy before `isBlocked()` answers no.
     *
     * The old debt counts: any purchase pays it first. A debt of the OTHER type
     * is not payable by this purchase, but it does use up the shared ceiling.
     */
    public function creditsNeededFor(CreditSessionType $type, int $floor): int
    {
        $net = $this->owned($type) + ($type === CreditSessionType::Any ? 0 : min(0, $this->owned(CreditSessionType::Any)));
        $otherDebt = $this->debt() - max(0, -$net);

        return max(1, 1 - $net + min(0, $floor + $otherDebt));
    }

    /** What is owed across the rows; credit in one row never hides debt in another. */
    public function debt(): int
    {
        return (int) $this->rows->sum(fn (CreditBalance $row): int => max(0, -$row->remaining_credits));
    }

    /** @return list<CreditSessionType> the rows that may pay, in the order they are drawn */
    private function payersOf(?CreditSessionType $type): array
    {
        return match ($type) {
            null => CreditSessionType::cases(),
            CreditSessionType::Any => [CreditSessionType::Any],
            default => [$type, CreditSessionType::Any],
        };
    }

    private function owned(CreditSessionType $type): int
    {
        return $this->row($type)->remaining_credits ?? 0;
    }

    private function free(CreditSessionType $type): int
    {
        $row = $this->row($type);

        return $row === null ? 0 : $row->remaining_credits - $row->held_credits;
    }
}
