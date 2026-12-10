<?php

declare(strict_types=1);

use App\Modules\Marketplace\Models\TeacherProfile;
use App\Modules\Settlement\Models\TeachingUnit;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

/*
| The teacher's earnings screen pages their units by `delivered_at DESC` for one
| teacher in one workspace. No index ended in `delivered_at` after that pair, so
| every page sorted the teacher's whole unit history (one row per seat taught).
*/

it('pages a teacher\'s units in index order, never sorting their whole history', function (): void {
    [$workspace, $owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($workspace, $owner);
    $teacher = TeacherProfile::factory()->create(['user_id' => $owner->getKey()]);
    TeachingUnit::factory()->count(3)->create(['teacher_profile_id' => $teacher->getKey()]);

    Sanctum::actingAs($owner);

    $plans = sqlitePlansOn('teaching_units', function (): void {
        $this->getJson('/api/v1/settlement/units')->assertOk()->assertJsonCount(3, 'data');
    });

    // The paginator's count and the page itself.
    expect($plans)->toHaveCount(2);

    foreach ($plans as $plan) {
        expect($plan)->toContain('INDEX teaching_units_teacher_delivered_index')
            ->not->toContain('USE TEMP B-TREE FOR ORDER BY')
            ->not->toContain('SCAN teaching_units');
    }
});

it('drops the index on rollback and adds it back on migrate, idempotently', function (): void {
    $migration = require app_path('Modules/Settlement/Database/Migrations/2026_12_10_000200_index_teaching_units_by_teacher_delivered_at.php');

    expect(Schema::hasIndex('teaching_units', 'teaching_units_teacher_delivered_index'))->toBeTrue();

    $migration->down();
    $migration->down();
    expect(Schema::hasIndex('teaching_units', 'teaching_units_teacher_delivered_index'))->toBeFalse();

    $migration->up();
    $migration->up();
    expect(Schema::hasIndex('teaching_units', 'teaching_units_teacher_delivered_index'))->toBeTrue();
});
