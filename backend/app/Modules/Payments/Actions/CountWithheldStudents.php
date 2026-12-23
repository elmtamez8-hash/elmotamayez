<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions;

use App\Modules\Payments\Models\CreditBalance;
use App\Modules\Payments\Support\WithholdingReader;
use App\Modules\Tenancy\Models\Workspace;
use App\Shared\Actions\Action;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * How many PEOPLE in a workspace are withheld in at least one course.
 *
 * The teacher's balances panel is paginated ({@see ListStudentBalances}), so a
 * caller that counted the withheld rows of the page it was handed would be
 * counting one page — quietly wrong for exactly the teachers with the most
 * students. This counts over every row, once, on the server.
 *
 * Distinct students, never rows: withholding is per course, so one student
 * stopped in two subjects is two rows and one person — counting rows tells the
 * teacher about twice the people they have.
 *
 * Derived by the same {@see WithholdingReader::stamp()} the rows use, never by a
 * predicate written beside it: `is_withheld` is five inputs deep, and a second
 * spelling of it in SQL is a dashboard that disagrees with the panel one click
 * away. Only a balance can be withheld (a student with no balance row holds
 * nothing and is not withheld), so the walk is over balances whose enrolment is
 * active, in one query plus the stamp's own reads.
 */
class CountWithheldStudents extends Action
{
    public function __construct(
        private readonly WithholdingReader $withholding,
    ) {}

    /**
     * `$courseIds` narrows the count exactly as it narrows
     * {@see ListStudentBalances::handle()} — a confined assistant's card counts
     * the people their table lists, never the whole workspace.
     *
     * @param  list<int>|null  $courseIds
     */
    public function handle(Workspace $workspace, ?array $courseIds = null): int
    {
        $balances = CreditBalance::query()
            ->where('workspace_id', $workspace->getKey())
            ->when($courseIds !== null, fn ($query) => $query->whereIn('credit_balances.course_id', $courseIds ?? []))
            ->whereExists(fn (QueryBuilder $query) => $query->selectRaw('1')
                ->from('enrollments')
                ->whereColumn('enrollments.student_user_id', 'credit_balances.student_user_id')
                ->whereColumn('enrollments.course_id', 'credit_balances.course_id')
                ->where('enrollments.workspace_id', $workspace->getKey())
                ->where('enrollments.status', 'active'))
            // The same two orphans the panel skips, so the card never counts a
            // person the panel does not list.
            ->whereExists(fn (QueryBuilder $query) => $query->selectRaw('1')
                ->from('users')
                ->whereColumn('users.id', 'credit_balances.student_user_id'))
            ->whereExists(fn (QueryBuilder $query) => $query->selectRaw('1')
                ->from('courses')
                ->whereColumn('courses.id', 'credit_balances.course_id'))
            /*
            | ⚠️ A NECESSARY CONDITION, NEVER THE PREDICATE. `stamp()` below still
            | decides every row it is handed; this only stops handing it rows it
            | can never mark, so every paying student is not hydrated and stamped
            | on each dashboard load to find the few who owe.
            |
            | The proof, from `CreditLedger`: `isBlocked()` returns false whenever
            | `canAfford($balance, 1, $floor)`, i.e. `remaining - 1 >= floor`; and
            | `floorFor()` returns either `0` or `-credit_limit_credits`, whatever
            | the mode, exam window or consent. With `remaining >= 1` and
            | `credit_limit_credits >= 0` the floor is `<= 0 <= remaining - 1`, so
            | the row is never withheld. Everything else is walked: a balance below
            | one, or a negative ceiling (whose floor could be POSITIVE). Columns
            | are compared to literals only — no floor arithmetic in SQL, which is
            | where MySQL's unsigned overflow lives (`database.md`). Grouped in one
            | closure so the conditions above are not swallowed by the OR.
            */
            ->where(fn ($query) => $query
                // Withheld is a fact about ALL the student's rows in the course, so
                // one row that can still pay takes the others out with it (044).
                ->whereNotExists(fn (QueryBuilder $paying) => $paying->selectRaw('1')
                    ->from('credit_balances as paying')
                    ->whereColumn('paying.student_user_id', 'credit_balances.student_user_id')
                    ->whereColumn('paying.course_id', 'credit_balances.course_id')
                    ->where('paying.remaining_credits', '>=', 1))
                ->orWhere('credit_balances.credit_limit_credits', '<', 0))
            // Not in chunks: a page boundary between two rows of one student would
            // judge each half alone. These are only the students who cannot pay.
            ->get();

        return $this->withholding->stamp($balances)
            ->filter(fn (CreditBalance $balance): bool => (bool) $balance->getAttribute('is_withheld'))
            ->pluck('student_user_id')
            ->unique()
            ->count();
    }
}
