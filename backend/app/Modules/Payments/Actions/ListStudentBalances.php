<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions;

use App\Modules\Learning\Models\Enrollment;
use App\Modules\Payments\Models\CreditBalance;
use App\Modules\Payments\Support\CourseCredits;
use App\Modules\Payments\Support\WithholdingReader;
use App\Modules\Tenancy\Models\Workspace;
use App\Shared\Actions\Action;
use App\Shared\Contracts\AccountStanding;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * One row per (student × course) for the teacher's panel.
 *
 * ⚠️ DRIVEN FROM `enrollments`, NEVER FROM `credit_balances`. The account is
 * created lazily, so a student who has not bought anything yet HAS NO BALANCE
 * ROW — and they are precisely the row a teacher needs to see. Leading from the
 * balances would show a panel that fills up as people pay, which reads as
 * "everyone is fine" on the day a class starts.
 *
 * ⚠️ AND NEVER SUMMED ACROSS COURSES. +10 in maths and −6 in physics reads as
 * +4 and unblocked, while the design withholds per course precisely so the
 * paid-up course stays open. A total here is a wrong answer, not a compact one.
 *
 * A fixed number of queries per PAGE whatever the size of the class (NFR-012):
 * the page's enrolments and their count, their balances, and the withholding
 * reader's one pass over the workspaces involved. Nothing in this class runs per
 * row, and {@see AccountStanding} is deliberately not called from here — asking
 * it once per student is the N+1 the contract forbids by name.
 *
 * ⚠️ PAGINATED, because the list was the whole workspace in one response — every
 * active enrolment with its student and course hydrated, for a screen that shows
 * a table. A teacher with a few hundred students paid for all of them on every
 * visit. The one caller that needs a figure over EVERY row — the dashboard's
 * «طلاب محجوبون» card — reads {@see CountWithheldStudents} instead of
 * counting a page, which would undercount the moment the class passed one page
 * and say so nowhere.
 */
class ListStudentBalances extends Action
{
    public function __construct(
        private readonly WithholdingReader $withholding,
    ) {}

    /**
     * One page of rows. The paginator's collection is the ROWS, not the models.
     *
     * `$courseIds` narrows the rows to these courses — a confined assistant's
     * scope (spec 010 · FR-005); `null` is every course. ⚠️ `[]` is NOT `null`:
     * it narrows to nothing, and the caller never passes it for an unconfined
     * reader.
     *
     * @param  list<int>|null  $courseIds
     * @return LengthAwarePaginator<int, array<string, scalar>>
     */
    public function handle(Workspace $workspace, int $perPage = 50, int $page = 1, ?array $courseIds = null): LengthAwarePaginator
    {
        $paginator = Enrollment::query()
            ->where('workspace_id', $workspace->getKey())
            ->where('status', 'active')
            // In SQL, before the page is cut — the same reason as the orphans below.
            ->when($courseIds !== null, fn ($query) => $query->whereIn('course_id', $courseIds ?? []))
            // Orphans are excluded IN SQL as well as below: filtered only after
            // the page is cut, a page would come back short and the total would
            // count people who are not on any page.
            ->whereExists(fn (QueryBuilder $query) => $query->selectRaw('1')
                ->from('users')
                ->whereColumn('users.id', 'enrollments.student_user_id'))
            ->whereExists(fn (QueryBuilder $query) => $query->selectRaw('1')
                ->from('courses')
                ->whereColumn('courses.id', 'enrollments.course_id'))
            ->with(['student:id,uuid,first_name,last_name', 'course:id,uuid,title'])
            // A stable order, or a row can appear on two pages and another on
            // none as enrolments arrive between two requests.
            ->orderBy('id')
            ->paginate($perPage, ['*'], 'page', $page);

        $enrollments = $paginator->getCollection();

        if ($enrollments->isEmpty()) {
            return $this->pageOf(collect(), $paginator);
        }

        $balances = $this->balancesFor($workspace, $enrollments);

        /*
         | ⚠️ AN ORPHANED ENROLMENT TOOK THE WHOLE PANEL DOWN WITH A 500, and the
         | column that would have prevented it does not exist: `student_user_id`
         | is a bare `unsignedBigInteger` with an index and NO foreign key, on
         | MySQL as much as on SQLite. So a user row that goes away — an erasure
         | under spec 013, a hand-run delete, an e2e teardown — leaves its
         | enrolment behind, `$enrollment->student` resolves to null, and reading
         | `->uuid` off it is `ErrorException: Attempt to read property "uuid" on
         | null`. Not for that row: for the REQUEST. Every student in the
         | workspace disappears from the teacher's screen, permanently, over one
         | record that names nobody.
         |
         | Skipping is the honest answer rather than a placeholder row: the panel
         | exists so a teacher can chase a student about credits, and there is no
         | one left to chase. Found by walking the product (`029` · `T057`) — the
         | suite could not see it, because every fixture builds the enrolment
         | from a student it just created.
         |
         | ⚠️ `getRelation()` AND NOT `->student`, BECAUSE THE MODEL'S ANNOTATION
         | SAYS THE RELATION CANNOT BE NULL — and it is wrong: it reasons from
         | «course_id is NOT NULL», which is a statement about the COLUMN and not
         | about the row it points at. Retyping both to `?Course`/`?User` is the
         | real fix and it is **thirty-one PHPStan errors across nine files**, in
         | every module that dereferences an enrolment's course — a change of its
         | own, not a line inside a dashboard. The deeper fix is the FOREIGN KEY
         | neither column has, which would make the annotation true and delete
         | this filter; that is a migration with platform-wide deletion semantics
         | behind it. Reading the loaded relation directly is neither a cast nor a
         | suppression: it asks for what is actually there.
         |
         | ⚠️ AND THAT MAKES THE EAGER LOAD ABOVE LOAD-BEARING FOR THE GUARD, not
         | only for the query count: `getRelation()` on a relation nobody loaded
         | throws `RelationNotFoundException` rather than answering null. Drop the
         | `->with([...])` to «save a query» and this filter becomes a different
         | 500.
         */
        $rows = $enrollments
            ->filter(fn (Enrollment $enrollment): bool => $enrollment->getRelation('student') !== null
                && $enrollment->getRelation('course') !== null)
            ->map(function (Enrollment $enrollment) use ($balances): array {
                // Every type together: the teacher is shown lessons, not rows (044).
                $rows = $balances->get($enrollment->student_user_id.':'.$enrollment->course_id);
                $balance = $rows?->first();

                /** @var array<string, scalar> $row */
                $row = [
                    'student_uuid' => $enrollment->student->uuid,
                    'student_name' => $enrollment->student->name,
                    'course_uuid' => $enrollment->course->uuid,
                    'course_title' => $enrollment->course->title,
                    // Zeros, not nulls. A student with no balance row holds nothing,
                    // which is a number — and a null here renders as a blank cell
                    // that reads like "not loaded" rather than "none".
                    'remaining_credits' => (int) ($rows?->sum('remaining_credits') ?? 0),
                    'purchased_credits' => (int) ($rows?->sum('purchased_credits') ?? 0),
                    'consumed_credits' => (int) ($rows?->sum('consumed_credits') ?? 0),
                    'credit_limit_credits' => $balance === null ? 0 : $balance->credit_limit_credits,
                    'is_withheld' => $balance !== null && (bool) $balance->getAttribute('is_withheld'),
                ];

                return $row;
            })->values();

        return $this->pageOf($rows, $paginator);
    }

    /**
     * The same page, carrying rows instead of models.
     *
     * @param  Collection<int, array<string, scalar>>  $rows
     * @param  LengthAwarePaginator<int, Enrollment>  $source
     * @return LengthAwarePaginator<int, array<string, scalar>>
     */
    private function pageOf(Collection $rows, LengthAwarePaginator $source): LengthAwarePaginator
    {
        return new LengthAwarePaginator($rows, $source->total(), $source->perPage(), $source->currentPage());
    }

    /**
     * Balances grouped by student and course, withholding already stamped.
     *
     * `student_user_id` is denormalised onto the balance, which is what lets
     * this be one query: without it the join would go through
     * `student_credit_accounts` — three tables for a two-table question, with a
     * left-hand side that has to survive a missing row in the middle.
     *
     * @param  Collection<int, Enrollment>  $enrollments
     * @return Collection<string, Collection<int, CreditBalance>>
     */
    private function balancesFor(Workspace $workspace, Collection $enrollments): Collection
    {
        $balances = CreditBalance::query()
            ->where('workspace_id', $workspace->getKey())
            ->whereIn('student_user_id', $enrollments->pluck('student_user_id')->unique()->all())
            ->whereIn('course_id', $enrollments->pluck('course_id')->unique()->all())
            ->get();

        return $this->withholding->stamp($balances)
            ->groupBy(CourseCredits::keyOf(...));
    }
}
