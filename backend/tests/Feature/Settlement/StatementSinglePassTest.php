<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\LiveSessions\Enums\ClassSessionType;
use App\Modules\Marketplace\Models\TeacherProfile;
use App\Modules\Settlement\Actions\BuildTeacherStatement;
use App\Modules\Settlement\Enums\SettlementBasis;
use App\Modules\Settlement\Enums\TeachingUnitStatus;
use App\Modules\Settlement\Models\SettlementRate;
use App\Modules\Settlement\Models\TeachingUnit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\StreamedResponse;

/*
| The statement's unit counts come from ONE grouped read of the open window
| (`GROUP BY status, session_type`), and the export streams its rows instead of
| building the whole file in memory first.
|
| The fixture carries the case a fold most easily gets wrong: a session type
| whose ONLY units are reversed. The by-type split excludes reversals, so that
| type must be ABSENT from it — not present with a zero — exactly as the
| separate `GROUP BY session_type` answered.
*/

beforeEach(function (): void {
    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($this->workspace, $this->owner);

    $this->teacher = TeacherProfile::factory()->create(['user_id' => $this->owner->getKey()]);

    SettlementRate::factory()->create([
        'teacher_profile_id' => $this->teacher->getKey(),
        'amount_minor' => 5000,
        'effective_from' => CarbonImmutable::now()->subYear(),
    ]);
});

it('counts the open window exactly as the three separate reads did', function (): void {
    [$one, $two, $three] = User::factory()->count(3)->create();
    $teacherId = $this->teacher->getKey();

    $unit = fn (User $student, ClassSessionType $type, TeachingUnitStatus $status) => TeachingUnit::factory()->create([
        'teacher_profile_id' => $teacherId,
        'student_user_id' => $student->getKey(),
        'session_type' => $type,
        'status' => $status,
    ]);

    $unit($one, ClassSessionType::Individual, TeachingUnitStatus::Accrued);
    $unit($two, ClassSessionType::Individual, TeachingUnitStatus::Accrued);
    $unit($one, ClassSessionType::Individual, TeachingUnitStatus::Disputed);
    $unit($two, ClassSessionType::Individual, TeachingUnitStatus::PendingPackage);
    // Group work that was only ever reversed: absent from the split, counted as reversed.
    $unit($three, ClassSessionType::Group, TeachingUnitStatus::Reversed);
    // Somebody else's unit: never in this statement.
    TeachingUnit::factory()->create(['student_user_id' => $three->getKey(), 'status' => TeachingUnitStatus::Accrued]);

    $statement = app(BuildTeacherStatement::class)->handle($this->teacher);

    expect($statement->unitCounts)->toBe([
        'pending_package' => 1,
        'accrued' => 2,
        'disputed' => 1,
        'settled' => 0,
        'reversed' => 1,
    ])
        ->and($statement->unitsByType)->toBe(['individual' => 4])
        ->and($statement->studentsCount)->toBe(2);

    // Both types present, neither only reversed.
    $unit($three, ClassSessionType::Group, TeachingUnitStatus::Settled);

    $statement = app(BuildTeacherStatement::class)->handle($this->teacher);
    $byType = $statement->unitsByType;
    ksort($byType);

    expect($byType)->toBe(['group' => 1, 'individual' => 4])
        ->and($statement->unitCounts['settled'])->toBe(1)
        ->and($statement->studentsCount)->toBe(3);
});

it('reads the open window\'s units in one grouped query', function (): void {
    TeachingUnit::factory()->count(3)->create(['teacher_profile_id' => $this->teacher->getKey()]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    app(BuildTeacherStatement::class)->handle($this->teacher);
    $log = DB::getQueryLog();
    DB::disableQueryLog();

    // Status counts and the by-type split come from ONE `GROUP BY` over the
    // window (they were two); the distinct-student count stays its own read.
    $grouped = collect($log)->map(fn (array $q): string => strtolower((string) $q['query']))
        ->filter(fn (string $sql): bool => str_contains($sql, 'from "teaching_units"') && str_contains($sql, 'group by'));

    expect($grouped)->toHaveCount(1)
        ->and($grouped->first())->toContain('group by "status", "session_type"');
});

function statementExportUnits(TeacherProfile $teacher, int $workspaceId, int $studentId, int $from, int $count): void
{
    $stamp = CarbonImmutable::now()->toDateTimeString();

    foreach (array_chunk(range($from, $from + $count - 1), 250) as $ids) {
        DB::table('teaching_units')->insert(array_map(fn (int $id): array => [
            'uuid' => (string) Str::uuid(),
            'workspace_id' => $workspaceId,
            'student_user_id' => $studentId,
            'teacher_profile_id' => $teacher->getKey(),
            'class_session_id' => $id,
            'session_type' => ClassSessionType::Individual->value,
            'amount_minor' => 5000,
            'currency' => 'QAR',
            'frozen_seats' => 1,
            'basis' => SettlementBasis::FrozenSeat->value,
            'status' => TeachingUnitStatus::Accrued->value,
            'recording_fault' => false,
            'needs_review' => false,
            'delivered_at' => $stamp,
            'accrued_at' => $stamp,
            'reversal_of_id' => 0,
            'created_at' => $stamp,
            'updated_at' => $stamp,
        ], $ids));
    }
}

/** @return array{0: int, 1: int} [bytes written, peak memory above the start] */
function statementExportMeasure(): array
{
    gc_collect_cycles();
    memory_reset_peak_usage();
    $base = memory_get_usage();

    $response = test()->get('/api/v1/settlement/statement/export')->assertOk()->baseResponse;
    expect($response)->toBeInstanceOf(StreamedResponse::class);

    $written = 0;
    ob_start(function (string $chunk) use (&$written): string {
        $written += strlen($chunk);

        return '';
    }, 8192);
    $response->sendContent();
    ob_end_clean();

    return [$written, memory_get_peak_usage() - $base];
}

it('streams the export, so its memory does not grow with the file', function (): void {
    Sanctum::actingAs($this->owner);

    $workspaceId = (int) $this->workspace->getKey();
    $studentId = (int) $this->owner->getKey();

    statementExportUnits($this->teacher, $workspaceId, $studentId, 1, 2_000);
    statementExportMeasure(); // warm
    [$smallSize, $smallPeak] = statementExportMeasure();

    statementExportUnits($this->teacher, $workspaceId, $studentId, 2_001, 6_000);
    [$largeSize, $largePeak] = statementExportMeasure();

    // A file held in memory grows the peak by at least the file's growth (it was
    // held twice: a temp stream, then a string). A streamed one grows it by none
    // of it — the rows leave a chunk of models at a time.
    expect($largeSize)->toBeGreaterThan($smallSize * 3)
        ->and($largePeak - $smallPeak)->toBeLessThan(intdiv($largeSize - $smallSize, 2));
});
