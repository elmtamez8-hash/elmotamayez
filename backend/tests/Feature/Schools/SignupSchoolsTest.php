<?php

declare(strict_types=1);

use App\Modules\Marketplace\Models\GradeLevel;
use App\Modules\Schools\Models\School;
use App\Shared\Contracts\SchoolDirectory;

/*
| Spec 041 · US1 — `GET /signup/schools`, the picker's list (T027).
|
| ⚠️ ASCII NEEDLES OR STRUCTURE, NEVER ARABIC TEXT: `getContent()` escapes
| non-ASCII (`testing.md`). Fixtures are in `ZZ` so the fifteen seeded Qatari
| schools never decide an assertion.
*/

beforeEach(function (): void {
    $this->asGuest();
});

/** @return array<string, array{uuid: string, name: string, country: string, stages: list<string>}> */
function signupSchoolsByUuid(): array
{
    return collect(test()->getJson('/api/v1/signup/schools')->assertOk()->json('schools'))
        ->keyBy('uuid')
        ->all();
}

it('answers the required countries and one row per offered school', function (): void {
    $school = School::factory()->withStages('preparatory', 'secondary')->create();

    $payload = $this->getJson('/api/v1/signup/schools')->assertOk()->json();

    expect(array_keys($payload))->toBe(['required_countries', 'schools'])
        ->and($payload['required_countries'])->toBe(['QA']);

    $row = collect($payload['schools'])->firstWhere('uuid', $school->uuid);

    expect($row)->toBe([
        'uuid' => $school->uuid,
        'name' => $school->name,
        'country' => 'ZZ',
        'stages' => ['preparatory', 'secondary'],
    ]);
});

it('carries the seeded Qatari schools', function (): void {
    $qatari = collect($this->getJson('/api/v1/signup/schools')->json('schools'))->where('country', 'QA');

    expect($qatari)->toHaveCount(15);
});

it('leaves out a hidden school, an inactive stage, and a school with no active stage', function (): void {
    $hidden = School::factory()->hidden()->withStages('preparatory')->create();
    $mixed = School::factory()->withStages('preparatory', 'secondary')->create();
    $orphan = School::factory()->withStages('secondary')->create();

    GradeLevel::query()->where('slug', 'secondary')->update(['is_active' => false]);

    $rows = signupSchoolsByUuid();

    expect($rows)->not->toHaveKey($hidden->uuid)
        ->and($rows)->not->toHaveKey($orphan->uuid)
        ->and($rows[$mixed->uuid]['stages'])->toBe(['preparatory']);
});

it('drops the cached list when a school is saved', function (): void {
    $school = School::factory()->withStages('preparatory')->create();

    expect(signupSchoolsByUuid())->toHaveKey($school->uuid);

    $school->update(['is_active' => false]);

    expect(signupSchoolsByUuid())->not->toHaveKey($school->uuid);
});

it('drops the cached list when the stages are synced, with no save of the school', function (): void {
    /*
    | ⚠️ `sync()` FIRES NOTHING ON THE SCHOOL. The flush comes from the
    | `SchoolStage` pivot's own events; without them the list would keep offering
    | the old stages while the door, which asks the live rows, refuses them. The
    | panel's stages relation writes through this same `sync()`/attach path —
    | its own page-level test arrives with the Schools resource (US5).
    */
    $school = School::factory()->withStages('preparatory')->create();

    expect(signupSchoolsByUuid()[$school->uuid]['stages'])->toBe(['preparatory']);

    $school->stages()->sync(GradeLevel::query()->where('slug', 'secondary')->pluck('id')->all());

    expect(signupSchoolsByUuid()[$school->uuid]['stages'])->toBe(['secondary']);
});

it('accepts at the door every school it lists for a stage — door = screen', function (): void {
    School::factory()->hidden()->withStages('preparatory')->create();

    $directory = app(SchoolDirectory::class);
    $checked = 0;

    foreach ($this->getJson('/api/v1/signup/schools')->json('schools') as $row) {
        foreach ($row['stages'] as $stage) {
            expect($directory->isOffered($row['uuid'], $row['country'], $stage))
                ->toBeTrue("{$row['uuid']} listed for {$stage}");
            $checked++;
        }
    }

    // Sanity: a list that came back empty would pass the loop by checking nothing.
    expect($checked)->toBeGreaterThan(0);
});
