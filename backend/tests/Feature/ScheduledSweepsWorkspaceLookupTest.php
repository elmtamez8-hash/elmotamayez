<?php

declare(strict_types=1);

use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\Marketplace\Models\TeacherProfile;
use App\Modules\Media\Actions\CompleteMediaUpload;
use App\Modules\Media\Enums\MediaAssetStatus;
use App\Modules\Media\Jobs\ReconcileAssetStatus;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Payments\Actions\ChargeSessionSeats;
use App\Modules\Payments\Actions\EvaluateCreditLimit;
use App\Modules\Payments\Jobs\ChargeUnbilledDeliveriesJob;
use App\Modules\Payments\Jobs\EvaluateCreditLimitsJob;
use App\Modules\Payments\Models\CreditBalance;
use App\Modules\Payments\Support\BillingSettings;
use App\Modules\Settlement\Actions\CloseSettlementPeriod;
use App\Modules\Settlement\Actions\ReleasePendingUnits;
use App\Modules\Settlement\Enums\SettlementPeriodStatus;
use App\Modules\Settlement\Enums\TeachingUnitStatus;
use App\Modules\Settlement\Jobs\CloseDueSettlementPeriodsJob;
use App\Modules\Settlement\Jobs\ReleasePendingUnitsJob;
use App\Modules\Settlement\Models\SettlementPeriod;
use App\Modules\Settlement\Models\TeachingUnit;
use App\Modules\Settlement\Support\SettlementWindow;
use App\Shared\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

/*
| The cross-workspace sweeps walk rows from every tenant and wrap each one in
| `forWorkspace()`. They used to look the workspace up once PER ROW — the same
| SELECT, again and again, for every row of one workspace. The workspaces are
| read once per walk (once per chunk for the chunked one) now; which rows are
| processed, and the `forWorkspace()` around each, are unchanged.
|
| The Action behind each sweep is mocked so the count is the sweep's own.
*/

beforeEach(function (): void {
    Queue::fake();

    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($this->workspace, $this->owner);

    $this->workspaceReads = 0;
});

function countWorkspaceReads(): void
{
    DB::listen(function (QueryExecuted $query): void {
        if (str_contains($query->sql, 'from "workspaces"')) {
            test()->workspaceReads++;
        }
    });
}

it('reads the workspace once for every waiting unit of one workspace, and each session once', function (): void {
    $teacher = TeacherProfile::factory()->create(['user_id' => $this->owner->getKey()]);
    $sessions = ClassSession::factory()->count(3)->create(['teacher_profile_id' => $teacher->getKey()]);

    // Two waiting units (two seats) on every session.
    foreach ($sessions as $session) {
        TeachingUnit::factory()->count(2)->create([
            'teacher_profile_id' => $teacher->getKey(),
            'class_session_id' => $session->getKey(),
            'status' => TeachingUnitStatus::PendingPackage,
        ]);
    }

    $this->mock(ReleasePendingUnits::class)->shouldReceive('handle')->times(3);

    $hydratedUnits = 0;
    Event::listen('eloquent.retrieved: '.TeachingUnit::class, function () use (&$hydratedUnits): void {
        $hydratedUnits++;
    });

    countWorkspaceReads();

    app(ReleasePendingUnitsJob::class)->handle(app(WorkspaceContext::class), app(ReleasePendingUnits::class));

    expect($this->workspaceReads)->toBe(1)
        // De-duplicated in SQL: one row per session, not one per seat.
        ->and($hydratedUnits)->toBe(3);
});

it('reads the workspace once for every unbilled delivery of one workspace', function (): void {
    ClassSession::factory()->count(3)->create([
        'delivered_at' => now()->subHour(),
        'charged_at' => null,
    ]);

    $this->mock(ChargeSessionSeats::class)->shouldReceive('handle')->times(3);

    countWorkspaceReads();

    app(ChargeUnbilledDeliveriesJob::class)->handle(app(WorkspaceContext::class), app(ChargeSessionSeats::class));

    expect($this->workspaceReads)->toBe(1);
});

it('reads the workspace once for every overdue balance of one workspace', function (): void {
    CreditBalance::factory()->count(3)->create([
        'workspace_id' => $this->workspace->getKey(),
        'negative_since' => now()->subYear(),
    ]);

    $this->mock(EvaluateCreditLimit::class)->shouldReceive('handle')->times(3);

    countWorkspaceReads();

    app(EvaluateCreditLimitsJob::class)->handle(
        app(WorkspaceContext::class),
        app(EvaluateCreditLimit::class),
        app(BillingSettings::class),
    );

    expect($this->workspaceReads)->toBe(1);
});

it('reads the workspace once per chunk of processing assets', function (): void {
    $assets = MediaAsset::factory()->count(3)->create(['status' => MediaAssetStatus::Processing]);

    MediaAsset::query()->withoutWorkspaceScope()
        ->whereIn('id', $assets->modelKeys())
        ->update(['updated_at' => now()->subMinutes(10)]);

    $this->mock(CompleteMediaUpload::class)->shouldReceive('handle')->times(3);

    countWorkspaceReads();

    app(ReconcileAssetStatus::class)->handle(app(CompleteMediaUpload::class));

    expect($this->workspaceReads)->toBe(1);
});

it('reads the workspace once for every teacher with unclaimed work in it', function (): void {
    foreach (range(1, 3) as $ignored) {
        $teacher = TeacherProfile::factory()->create();

        TeachingUnit::factory()->create([
            'teacher_profile_id' => $teacher->getKey(),
            'status' => TeachingUnitStatus::Accrued,
        ]);

        // An open window that has not ended yet: the sweep visits the teacher
        // and closes nothing.
        SettlementPeriod::factory()->create([
            'teacher_profile_id' => $teacher->getKey(),
            'starts_on' => CarbonImmutable::now()->subDays(5)->startOfDay(),
            'ends_on' => CarbonImmutable::now()->addDays(20)->startOfDay(),
            'status' => SettlementPeriodStatus::Open,
        ]);
    }

    $this->mock(CloseSettlementPeriod::class)->shouldNotReceive('handle');

    countWorkspaceReads();

    app(CloseDueSettlementPeriodsJob::class)->handle(
        app(WorkspaceContext::class),
        app(CloseSettlementPeriod::class),
        app(SettlementWindow::class),
    );

    expect($this->workspaceReads)->toBe(1);
});
