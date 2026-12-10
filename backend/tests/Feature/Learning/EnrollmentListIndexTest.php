<?php

declare(strict_types=1);

use App\Filament\Resources\EnrollmentResource\Pages\ListEnrollments;
use App\Models\User;
use App\Modules\Courses\Models\Course;
use App\Modules\Learning\Models\Enrollment;
use App\Shared\Support\WorkspaceContext;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

/*
| `/admin/enrollments` is platform-wide and opens sorted by `enrolled_at DESC`,
| which nothing indexed — every load sorted every enrolment on the platform to
| show ten.
*/

it('opens the platform-wide enrolment list in index order, never sorting the table', function (): void {
    [$workspace, $owner] = $this->createWorkspaceWithOwner();
    $course = app(WorkspaceContext::class)->forWorkspace(
        $workspace,
        fn (): Course => Course::factory()->create(['workspace_id' => $workspace->getKey(), 'created_by' => $owner->getKey()]),
    );

    foreach (range(1, 3) as $i) {
        Enrollment::query()->withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->getKey(),
            'course_id' => $course->getKey(),
            'student_user_id' => User::factory()->create()->getKey(),
            'source' => 'purchase',
            'status' => 'active',
            'enrolled_at' => now()->subDays($i),
        ]);
    }

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(User::factory()->create(['is_super_admin' => true]));

    $plans = sqlitePlansOn('enrollments', fn () => Livewire::test(ListEnrollments::class)->assertOk());

    expect(array_filter($plans, fn (string $plan): bool => str_contains($plan, 'enrollments_enrolled_at_index')))->not->toBeEmpty();

    foreach ($plans as $plan) {
        expect($plan)->not->toContain('USE TEMP B-TREE FOR ORDER BY');
    }
});

it('drops the index on rollback and adds it back on migrate, idempotently', function (): void {
    $migration = require app_path('Modules/Learning/Database/Migrations/2026_12_10_000200_index_enrollments_by_enrolled_at.php');

    expect(Schema::hasIndex('enrollments', 'enrollments_enrolled_at_index'))->toBeTrue();

    $migration->down();
    $migration->down();
    expect(Schema::hasIndex('enrollments', 'enrollments_enrolled_at_index'))->toBeFalse();

    $migration->up();
    $migration->up();
    expect(Schema::hasIndex('enrollments', 'enrollments_enrolled_at_index'))->toBeTrue();
});
