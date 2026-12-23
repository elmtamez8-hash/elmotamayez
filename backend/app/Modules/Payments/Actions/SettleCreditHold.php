<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions;

use App\Modules\Payments\Models\CreditBalance;
use App\Modules\Payments\Models\CreditHold;
use App\Modules\Payments\Support\CourseCredits;
use App\Modules\Payments\Support\CreditAccounts;
use App\Modules\Payments\Support\CreditLedger;
use App\Shared\Actions\Action;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * ٠٣٥ — ختمُ الحجز: إمّا خُصِمَ وإمّا عادَ إلى صاحبِه.
 *
 * ⚠️ THE CLAIM AND THE DECREMENT ARE ONE TRANSACTION. A worker killed between
 * them leaves `held_credits` permanently wrong — and nothing in the whole
 * product reads `credit_holds`, which is why the fourth nightly invariant had
 * to be written for it (`ReconcileCreditBalancesJob::holdsAgainstBalances()`).
 *
 * ⚠️ AND THE CLAIM IS `WHERE settled_at IS NULL`, WHICH IS BOTH THE CHECK AND
 * THE CLAIM. The settler is a listener AND a periodic sweep working the same
 * seats BY DESIGN, so a read-then-write releases twice — and releasing is not a
 * ledger entry, so no unique index absorbs the second one. The student would
 * simply gain a credit they never bought, and no invariant in the product would
 * see it. `lockForUpdate()` is banned: a no-op on SQLite.
 *
 * ⚠️ THE BULK FORM IS TWO STATEMENTS WHATEVER THE SEAT COUNT, and the counter is
 * written FROM A SUBQUERY rather than decremented. Absolute, so a double
 * settlement is a no-op; relative, and cancelling a thirty-seat session twice
 * takes sixty credits out of thirty students' balances.
 */
class SettleCreditHold extends Action
{
    public function __construct(
        private readonly CreditAccounts $accounts,
        private readonly CreditLedger $ledger,
    ) {}

    /**
     * Settle every live hold on this session, or only those of the students named.
     *
     * @param  list<int>  $studentUserIds  empty means every live hold on the session
     * @return int how many holds this call actually settled
     */
    public function handle(int $classSessionId, string $outcome, array $studentUserIds = []): int
    {
        return DB::transaction(function () use ($classSessionId, $outcome, $studentUserIds): int {
            $claim = DB::table('credit_holds')
                ->where('class_session_id', $classSessionId)
                ->whereNull('settled_at');

            if ($studentUserIds !== []) {
                $claim->whereIn('student_user_id', $studentUserIds);
            }

            // Read the balances BEFORE the claim: afterwards the rows no longer
            // match the predicate that finds them, and a second query would have
            // to re-derive the set from a column it has just overwritten.
            $balanceIds = (clone $claim)->distinct()->pluck('credit_balance_id')->all();

            // The students' rows first, by id, in the order every other writer takes
            // them — a release that took one row and then asked for the rest would
            // deadlock against a charge going the other way.
            $courses = $this->lockCourses($balanceIds);

            $settled = $claim->update([
                'settled_at' => now(),
                'outcome' => $outcome,
                'updated_at' => now(),
            ]);

            if ($settled === 0) {
                return 0;
            }

            /*
            | ⚠️ ABSOLUTE, FROM A SUBQUERY — never `decrement()`. Two settlers on
            | the same seats is the design, not an edge case: the charge listener
            | and `SweepStaleCreditHoldsJob` both settle, and the second one's
            | claim matching zero rows is what makes it harmless. A relative
            | decrement would still be applied by whichever call did match, and
            | the counter would drift below zero with nothing to notice.
            |
            | One statement for every balance touched, whatever the seat count.
            */
            DB::table('credit_balances')
                ->whereIn('id', $balanceIds)
                ->update([
                    'held_credits' => DB::raw(
                        '(SELECT COALESCE(SUM(h.credits), 0) FROM credit_holds h'
                        .' WHERE h.credit_balance_id = credit_balances.id AND h.settled_at IS NULL)'
                    ),
                    'updated_at' => now(),
                ]);

            // A seat let go of, or charged nothing, leaves credit free — which pays
            // what the same student owes in the same course (spec 044).
            foreach ($courses as [$courseId, $students]) {
                foreach ($students as $studentId => $credits) {
                    if ($credits->rows->count() > 1 && $credits->debt() > 0) {
                        $this->ledger->settleOwnDebts($this->accounts->creditsFor($studentId, $courseId, lock: true));
                    }
                }
            }

            return $settled;
        });
    }

    /**
     * @param  array<mixed>  $balanceIds
     * @return list<array{0: int, 1: Collection<int, CourseCredits>}> the course, and
     *                                                                its students' rows
     */
    private function lockCourses(array $balanceIds): array
    {
        return array_values(CreditBalance::query()
            ->withoutWorkspaceScope()
            ->whereIn('id', $balanceIds)
            ->get(['id', 'student_user_id', 'course_id'])
            ->groupBy('course_id')
            ->map(fn (Collection $rows, int|string $courseId): array => [
                (int) $courseId,
                $this->accounts->creditsForMany(
                    array_values($rows->map(fn (CreditBalance $row): int => (int) $row->student_user_id)->unique()->all()),
                    (int) $courseId,
                    lock: true,
                ),
            ])
            ->all());
    }

    /** Settle one named hold — the single-seat door. */
    public function one(CreditHold $hold, string $outcome): bool
    {
        return $this->handle(
            (int) $hold->class_session_id,
            $outcome,
            [(int) $hold->student_user_id],
        ) > 0;
    }
}
