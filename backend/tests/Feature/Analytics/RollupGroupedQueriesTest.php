<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Analytics\Jobs\RollUpPlatformMetricsJob;
use App\Modules\Analytics\Models\PlatformMetricDaily;
use App\Modules\Courses\Models\Course;
use App\Modules\Gamification\Support\GamificationCalendar;
use App\Modules\Identity\Models\StudentProfile;
use App\Modules\Learning\Enums\EnrollmentStatus;
use App\Modules\Learning\Models\Enrollment;
use App\Modules\Marketplace\Models\Region;
use App\Modules\Marketplace\Models\TeacherProfile;
use App\Modules\Payments\Models\CreditBalance;
use App\Modules\Payments\Models\Order;
use App\Modules\Tenancy\Models\Workspace;
use App\Shared\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/*
| The rollup reads every workspace in a handful of GROUPED queries rather than
| eight per workspace — and writes exactly the rows the per-workspace walk wrote.
|
| The fixture is built to catch the ways a grouped rewrite goes wrong: an EMPTY
| workspace (it must still get its five zero rows), a student enrolled in two
| workspaces and twice in one (distinct per workspace, distinct again on the
| platform row — never a sum), a soft-deleted teacher profile, orders on either
| side of the day, cancelled and expired enrolments, a student whose region is
| null and one with no profile at all. And it runs the job from INSIDE a
| workspace context, so a grouped query that forgot `withoutWorkspaceScope()`
| sees one workspace and fails here.
*/

function groupedRollupStudent(?int $regionId, bool $profile = true): User
{
    $student = User::factory()->create(['platform_role' => 'student']);

    if ($profile) {
        StudentProfile::query()->updateOrCreate(['user_id' => $student->getKey()], ['region_id' => $regionId]);
    }

    return $student;
}

function groupedRollupEnrol(Workspace $workspace, User $student, EnrollmentStatus $status): void
{
    app(WorkspaceContext::class)->forWorkspace($workspace, function () use ($workspace, $student, $status): void {
        Enrollment::factory()->create([
            'workspace_id' => $workspace->getKey(),
            'course_id' => Course::factory()->create(['workspace_id' => $workspace->getKey()])->getKey(),
            'student_user_id' => $student->getKey(),
            'status' => $status->value,
        ]);
    });
}

function groupedRollupOrder(Workspace $workspace, string $status, bool $today): void
{
    $order = Order::query()->withoutWorkspaceScope()->create([
        'workspace_id' => $workspace->getKey(),
        'user_id' => User::factory()->create()->getKey(),
        'amount_minor' => 1000,
        'currency' => 'QAR',
        'status' => $status,
    ]);

    if (! $today) {
        DB::table('orders')->where('id', $order->getKey())->update(['created_at' => now()->subDays(2)]);
    }
}

function groupedRollupRun(?Workspace $inside = null): void
{
    $run = fn () => app(RollUpPlatformMetricsJob::class)->handle(
        app(WorkspaceContext::class),
        app(GamificationCalendar::class),
    );

    $inside === null ? $run() : app(WorkspaceContext::class)->forWorkspace($inside, $run);
}

/** @return array<string, array{0: int, 1: int}> "workspace|metric|region" => [numerator, denominator] */
function groupedRollupRows(): array
{
    return PlatformMetricDaily::query()
        ->orderBy('workspace_id')->orderBy('metric_key')->orderBy('region_id')
        ->get()
        ->mapWithKeys(fn (PlatformMetricDaily $row): array => [
            $row->workspace_id.'|'.$row->metric_key.'|'.$row->region_id => [(int) $row->numerator, (int) $row->denominator],
        ])
        ->all();
}

beforeEach(function (): void {
    [$this->a] = $this->createWorkspaceWithOwner();
    [$this->b] = $this->createWorkspaceWithOwner();
    [$this->c] = $this->createWorkspaceWithOwner(); // empty: zero rows, not no rows

    $doha = (int) Region::query()->where('slug', 'doha')->sole()->getKey();

    $twoPlaces = groupedRollupStudent($doha);
    groupedRollupEnrol($this->a, $twoPlaces, EnrollmentStatus::Active);
    groupedRollupEnrol($this->a, $twoPlaces, EnrollmentStatus::Active);
    groupedRollupEnrol($this->b, $twoPlaces, EnrollmentStatus::Active);

    groupedRollupEnrol($this->a, groupedRollupStudent(null, profile: false), EnrollmentStatus::Cancelled);
    groupedRollupEnrol($this->b, groupedRollupStudent(null), EnrollmentStatus::Expired);
    groupedRollupEnrol($this->b, groupedRollupStudent(null), EnrollmentStatus::Active);
    groupedRollupEnrol($this->b, groupedRollupStudent(null, profile: false), EnrollmentStatus::Active);

    TeacherProfile::factory()->create(['workspace_id' => $this->a->getKey()]);
    TeacherProfile::factory()->create(['workspace_id' => $this->a->getKey()])->delete();
    TeacherProfile::factory()->create(['workspace_id' => $this->b->getKey()]);

    CreditBalance::factory()->create(['workspace_id' => $this->a->getKey(), 'remaining_credits' => -3]);
    CreditBalance::factory()->create(['workspace_id' => $this->a->getKey(), 'remaining_credits' => 5]);
    CreditBalance::factory()->create(['workspace_id' => $this->b->getKey(), 'remaining_credits' => -2]);

    groupedRollupOrder($this->a, 'approved', today: true);
    groupedRollupOrder($this->a, 'pending', today: true);
    groupedRollupOrder($this->a, 'approved', today: false);
    groupedRollupOrder($this->b, 'pending', today: true);

    $this->doha = $doha;
});

it('writes the same rows the per-workspace walk wrote', function (): void {
    groupedRollupRun(inside: $this->a);

    [$a, $b, $c] = [$this->a->getKey(), $this->b->getKey(), $this->c->getKey()];
    $doha = $this->doha;

    $expected = [];

    foreach ([
        0 => ['students' => 3, 'teachers' => 2, 'dues' => 5, 'collection' => [1, 3], 'dropout' => [2, 7], 'regions' => [0 => 1, $doha => 1]],
        $a => ['students' => 1, 'teachers' => 1, 'dues' => 3, 'collection' => [1, 2], 'dropout' => [1, 3], 'regions' => [$doha => 1]],
        $b => ['students' => 3, 'teachers' => 1, 'dues' => 2, 'collection' => [0, 1], 'dropout' => [1, 4], 'regions' => [0 => 1, $doha => 1]],
        $c => ['students' => 0, 'teachers' => 0, 'dues' => 0, 'collection' => [0, 0], 'dropout' => [0, 0], 'regions' => []],
    ] as $workspace => $m) {
        $expected[$workspace.'|students.active|0'] = [$m['students'], 0];
        $expected[$workspace.'|teachers.active|0'] = [$m['teachers'], 0];
        $expected[$workspace.'|dues.overdue_credits|0'] = [$m['dues'], 0];
        $expected[$workspace.'|collection.rate|0'] = $m['collection'];
        $expected[$workspace.'|dropout.rate|0'] = $m['dropout'];

        foreach ($m['regions'] as $region => $count) {
            $expected[$workspace.'|students.by_region|'.$region] = [$count, 0];
        }
    }

    $actual = groupedRollupRows();
    ksort($expected);
    ksort($actual);

    expect($actual)->toBe($expected);
});

it('costs the same number of queries at three workspaces as at six', function (): void {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        groupedRollupRun();
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $n;
    };

    $count(); // warm: settings and calendar reads cached once per process
    $three = $count();

    $this->createWorkspaceWithOwner();
    $this->createWorkspaceWithOwner();
    $this->createWorkspaceWithOwner();
    $six = $count();

    fwrite(STDERR, "rollup queries: three={$three} six={$six}\n");

    expect($six)->toBe($three);
});
