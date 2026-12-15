<?php

declare(strict_types=1);

namespace App\Modules\Analytics\Jobs;

use App\Modules\Analytics\Models\PlatformMetricDaily;
use App\Modules\Analytics\Support\MetricKey;
use App\Modules\Gamification\Support\GamificationCalendar;
use App\Modules\Learning\Enums\EnrollmentStatus;
use App\Modules\Learning\Models\Enrollment;
use App\Modules\Marketplace\Models\TeacherProfile;
use App\Modules\Payments\Enums\OrderStatus;
use App\Modules\Payments\Models\CreditBalance;
use App\Modules\Payments\Models\Order;
use App\Modules\Tenancy\Models\Workspace;
use App\Shared\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * The dashboard's source, computed once a night (spec 011 · FR-043 · FR-044).
 *
 * ⚠️ `forWorkspace()`, NEVER `set()`. `WorkspaceContext` is an application-wide
 * singleton that caches its resolution, so a `set()` in a job leaks the last
 * workspace it touched into whatever that worker handles next — Constitution I,
 * and `TrustScoreJobIsolationTest` fails the build over one anywhere under a
 * module's `Jobs/` directory.
 *
 * ⚠️ THE DAY'S WINDOW IS HALF-OPEN AND COMES FROM `GamificationCalendar`. Not
 * `whereDate()` — a function around the column throws away the index it was given
 * — and not `CONVERT_TZ()`, which returns NULL on any MySQL whose timezone tables
 * were never loaded and does not exist in SQLite at all: the predicate would then
 * match nothing, the rollup would write zeros, and no local test could see it.
 * The calendar is also the platform's ONE declaration of where midnight is; a
 * second one here would drift away from the class schedule.
 *
 * ⚠️ THE PLATFORM ROW IS COMPUTED, NOT SUMMED. `workspace_id = 0` runs the same
 * queries with `withoutWorkspaceScope()`; adding up the per-workspace numbers
 * would count a student enrolled with two teachers twice and report more students
 * than the platform has.
 *
 * ⚠️ THE WORKSPACES ARE READ GROUPED, never one at a time. Each metric family is
 * one `withoutWorkspaceScope()` query `GROUP BY workspace_id` (the regions one
 * `GROUP BY workspace_id, region_id`), so the night costs the same handful of
 * queries at three workspaces as at three thousand — eight per workspace inside
 * `forWorkspace()` was the walk this replaced. The rows are then written for
 * every id in `workspaces`, zeros for one the queries never mentioned:
 * `RollupGroupedQueriesTest` holds the row set to what that walk wrote.
 *
 * Idempotent by key: `upsert()` on `(date, metric_key, workspace_id, region_id)`,
 * so a second run of the same day rewrites the same rows rather than adding a
 * second set — `RollupIdempotencyTest` runs it twice for exactly that reason.
 */
class RollUpPlatformMetricsJob implements ShouldQueue
{
    use Queueable;

    /** @param  string|null  $day  `Y-m-d`, defaulting to today in the platform's timezone. */
    public function __construct(private readonly ?string $day = null) {}

    public function handle(WorkspaceContext $context, GamificationCalendar $calendar): void
    {
        $dayKey = $this->day ?? $calendar->dayKey();
        [$start, $end] = $calendar->dayBounds($dayKey);

        /** @var list<array<string, mixed>> $rows */
        $rows = [];

        // The platform's own totals first, outside every workspace.
        foreach ($this->metrics($start, $end, platform: true) as $key => [$numerator, $denominator]) {
            $rows[] = $this->row($dayKey, $key, 0, 0, $numerator, $denominator);
        }

        foreach ($this->regionCounts(platform: true) as $regionId => $count) {
            $rows[] = $this->row($dayKey, MetricKey::StudentsByRegion->value, 0, $regionId, $count, 0);
        }

        $perWorkspace = $this->metricsByWorkspace($start, $end);
        $regionsByWorkspace = $this->regionCountsByWorkspace();

        // Every workspace gets its rows, the empty ones as zeros: the loop is over
        // the workspaces, never over what the grouped queries happened to return.
        Workspace::query()->select('id')->chunkById(500, function ($workspaces) use ($perWorkspace, $regionsByWorkspace, $dayKey, &$rows): void {
            foreach ($workspaces as $workspace) {
                $workspaceId = (int) $workspace->getKey();

                foreach ($perWorkspace as $key => $values) {
                    [$numerator, $denominator] = $values[$workspaceId] ?? [0, 0];
                    $rows[] = $this->row($dayKey, $key, $workspaceId, 0, $numerator, $denominator);
                }

                foreach ($regionsByWorkspace[$workspaceId] ?? [] as $regionId => $count) {
                    $rows[] = $this->row($dayKey, MetricKey::StudentsByRegion->value, $workspaceId, $regionId, $count, 0);
                }
            }
        });

        foreach (array_chunk($rows, 200) as $chunk) {
            PlatformMetricDaily::query()->upsert(
                $chunk,
                ['date', 'metric_key', 'workspace_id', 'region_id'],
                ['numerator', 'denominator', 'computed_at', 'updated_at'],
            );
        }
    }

    /**
     * The five scalar metrics FR-040 names, for whichever scope is in force.
     *
     * @return array<string, array{0: int, 1: int}> metric key => [numerator, denominator]
     */
    private function metrics(CarbonImmutable $start, CarbonImmutable $end, bool $platform): array
    {
        $before = $end->toDateTimeString();

        $students = (int) $this->enrollments($platform)
            ->where('status', EnrollmentStatus::Active->value)
            ->where('created_at', '<', $before)
            ->distinct()
            ->count('student_user_id');

        $teachers = (int) ($platform ? TeacherProfile::query()->withoutWorkspaceScope() : TeacherProfile::query())
            ->where('created_at', '<', $before)
            ->count();

        /*
        | ⚠️ THE SIGN IS FLIPPED ONCE, HERE. A balance holds a debt as a NEGATIVE
        | remainder; «المستحقات المتأخرة» is read as a positive amount owed, and a
        | reader left to remember which way it points gets it wrong on the first
        | screen that shows both.
        */
        $owed = (int) ($platform ? CreditBalance::query()->withoutWorkspaceScope() : CreditBalance::query())
            ->where('remaining_credits', '<', 0)
            ->sum('remaining_credits');

        $ordersRaised = (int) $this->orders($platform, $start, $end)->count();
        $ordersCollected = (int) $this->orders($platform, $start, $end)
            ->where('status', OrderStatus::Approved->value)
            ->count();

        $enrolled = (int) $this->enrollments($platform)->where('created_at', '<', $before)->count();
        $dropped = (int) $this->enrollments($platform)
            ->where('created_at', '<', $before)
            ->whereIn('status', [EnrollmentStatus::Cancelled->value, EnrollmentStatus::Expired->value])
            ->count();

        return [
            MetricKey::StudentsActive->value => [$students, 0],
            MetricKey::TeachersActive->value => [$teachers, 0],
            MetricKey::DuesOverdue->value => [-$owed, 0],
            MetricKey::CollectionRate->value => [$ordersCollected, $ordersRaised],
            MetricKey::DropoutRate->value => [$dropped, $enrolled],
        ];
    }

    /**
     * Students per region, in ONE grouped query.
     *
     * A region nobody lives in is simply absent from this result; the reader
     * starts from `regions` and joins left, so it still appears with a zero
     * rather than dropping off the report.
     *
     * @return array<int, int> region id => student count (0 = «never asked»)
     */
    private function regionCounts(bool $platform): array
    {
        $rows = $this->enrollments($platform)
            ->join('student_profiles', 'student_profiles.user_id', '=', 'enrollments.student_user_id')
            ->where('enrollments.status', EnrollmentStatus::Active->value)
            ->groupBy('student_profiles.region_id')
            ->select([
                DB::raw('COALESCE(student_profiles.region_id, 0) as region'),
                DB::raw('COUNT(DISTINCT enrollments.student_user_id) as students'),
            ])
            ->get();

        /** @var array<int, int> $counts */
        $counts = [];

        foreach ($rows as $row) {
            $counts[(int) $row->getAttribute('region')] = (int) $row->getAttribute('students');
        }

        return $counts;
    }

    /**
     * The same five metrics for EVERY workspace at once: one grouped query per
     * metric family, keyed by `workspace_id`, each predicate the one `metrics()`
     * applies. A `COUNT(DISTINCT …)` inside `GROUP BY workspace_id` is exactly the
     * per-workspace distinct count, so nothing here is a sum of anything else.
     *
     * ⚠️ `withoutWorkspaceScope()` on every query, by name: the job runs with no
     * context set, and a scoped query read inside one would see a single workspace.
     * A workspace absent from a result is a zero, filled in by the caller.
     *
     * @return array<string, array<int, array{0: int, 1: int}>> metric key => workspace id => [numerator, denominator]
     */
    private function metricsByWorkspace(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $before = $end->toDateTimeString();
        $dropped = [EnrollmentStatus::Cancelled->value, EnrollmentStatus::Expired->value];

        $students = $teachers = $owed = $collection = $dropout = [];

        $enrollments = Enrollment::query()->withoutWorkspaceScope()->toBase()
            ->where('created_at', '<', $before)
            ->groupBy('workspace_id')
            ->select('workspace_id')
            ->selectRaw('COUNT(DISTINCT CASE WHEN status = ? THEN student_user_id END) as students', [EnrollmentStatus::Active->value])
            ->selectRaw('COUNT(*) as enrolled')
            ->selectRaw('SUM(CASE WHEN status IN (?, ?) THEN 1 ELSE 0 END) as dropped', $dropped)
            ->get();

        foreach ($enrollments as $row) {
            $students[(int) $row->workspace_id] = [(int) $row->students, 0];
            $dropout[(int) $row->workspace_id] = [(int) $row->dropped, (int) $row->enrolled];
        }

        $profiles = TeacherProfile::query()->withoutWorkspaceScope()->toBase()
            ->where('created_at', '<', $before)
            ->groupBy('workspace_id')
            ->select('workspace_id')
            ->selectRaw('COUNT(*) as teachers')
            ->get();

        foreach ($profiles as $row) {
            $teachers[(int) $row->workspace_id] = [(int) $row->teachers, 0];
        }

        // The sign flipped once, as in `metrics()`.
        $balances = CreditBalance::query()->withoutWorkspaceScope()->toBase()
            ->where('remaining_credits', '<', 0)
            ->groupBy('workspace_id')
            ->select('workspace_id')
            ->selectRaw('SUM(remaining_credits) as owed')
            ->get();

        foreach ($balances as $row) {
            $owed[(int) $row->workspace_id] = [-(int) $row->owed, 0];
        }

        $orders = $this->orders(true, $start, $end)->toBase()
            ->groupBy('workspace_id')
            ->select('workspace_id')
            ->selectRaw('COUNT(*) as raised')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as collected', [OrderStatus::Approved->value])
            ->get();

        foreach ($orders as $row) {
            $collection[(int) $row->workspace_id] = [(int) $row->collected, (int) $row->raised];
        }

        return [
            MetricKey::StudentsActive->value => $students,
            MetricKey::TeachersActive->value => $teachers,
            MetricKey::DuesOverdue->value => $owed,
            MetricKey::CollectionRate->value => $collection,
            MetricKey::DropoutRate->value => $dropout,
        ];
    }

    /**
     * `regionCounts()` for every workspace, in ONE query grouped by workspace and
     * region.
     *
     * @return array<int, array<int, int>> workspace id => region id => student count
     */
    private function regionCountsByWorkspace(): array
    {
        $rows = Enrollment::query()->withoutWorkspaceScope()->toBase()
            ->join('student_profiles', 'student_profiles.user_id', '=', 'enrollments.student_user_id')
            ->where('enrollments.status', EnrollmentStatus::Active->value)
            ->groupBy('enrollments.workspace_id', 'student_profiles.region_id')
            ->select([
                'enrollments.workspace_id as workspace',
                DB::raw('COALESCE(student_profiles.region_id, 0) as region'),
                DB::raw('COUNT(DISTINCT enrollments.student_user_id) as students'),
            ])
            ->get();

        /** @var array<int, array<int, int>> $counts */
        $counts = [];

        foreach ($rows as $row) {
            $counts[(int) $row->workspace][(int) $row->region] = (int) $row->students;
        }

        return $counts;
    }

    /** @return Builder<Enrollment> */
    private function enrollments(bool $platform): Builder
    {
        return $platform ? Enrollment::query()->withoutWorkspaceScope() : Enrollment::query();
    }

    /** @return Builder<Order> */
    private function orders(bool $platform, CarbonImmutable $start, CarbonImmutable $end): Builder
    {
        return ($platform ? Order::query()->withoutWorkspaceScope() : Order::query())
            ->where('created_at', '>=', $start->toDateTimeString())
            ->where('created_at', '<', $end->toDateTimeString());
    }

    /** @return array<string, mixed> */
    private function row(string $day, string $key, int $workspaceId, int $regionId, int $numerator, int $denominator): array
    {
        $now = CarbonImmutable::now();

        return [
            'date' => $day,
            'metric_key' => $key,
            'workspace_id' => $workspaceId,
            'region_id' => $regionId,
            'numerator' => $numerator,
            'denominator' => $denominator,
            'computed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }
}
