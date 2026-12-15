<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Identity\Support\PlatformRole;
use App\Modules\Marketplace\Models\Subject;
use App\Modules\Marketplace\Models\TeacherProfile;
use App\Modules\Schools\Models\School;
use App\Modules\Schools\Models\SchoolBook;
use App\Modules\Schools\Models\SchoolLink;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Support\Roles;
use App\Shared\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SchoolShelfFixtures as Shelf;

/*
| Spec 041 · US7 — the teacher sees the books of their schools, stages and
| subjects (T067).
|
| The teacher teaches preparatory MATHS at schools A and B. Every book or link
| outside that — physics, a secondary year, an inactive book, an unnamed school,
| a country's general link — is a fixture here, so a filter that drops a
| condition shows up as an extra uuid in the payload.
|
| ⚠️ UUIDS, NEVER ARABIC: `getContent()` escapes non-ASCII (`testing.md`).
*/

beforeEach(function (): void {
    Storage::fake('local');

    [$this->workspace, $this->teacher] = $this->createWorkspaceWithOwner();

    $this->math = Subject::factory()->create();
    $this->physics = Subject::factory()->create();

    $this->profile = teacherShelfProfile($this->workspace, $this->teacher, TeacherProfile::STATUS_APPROVED);

    $this->schoolA = School::factory()->withStages('preparatory', 'secondary')->create();
    $this->schoolB = School::factory()->withStages('preparatory')->create();
    $this->schoolC = School::factory()->withStages('preparatory')->create();
    teacherShelfLink($this->profile, $this->schoolA, $this->schoolB);

    $year7 = Shelf::yearId('year-7');
    $year8 = Shelf::yearId('year-8');
    $year10 = Shelf::yearId('year-10');
    $book = fn (School $school, int $year, ?Subject $subject, bool $active = true): SchoolBook => SchoolBook::factory()->create([
        'school_id' => $school->id,
        'school_year_id' => $year,
        'subject_id' => $subject?->id,
        'is_active' => $active,
    ]);

    $this->shown = [
        'a_math' => $book($this->schoolA, $year8, $this->math),
        'a_none' => $book($this->schoolA, $year8, null),
        'b_math' => $book($this->schoolB, $year7, $this->math),
    ];
    $this->hidden = [
        'a_physics' => $book($this->schoolA, $year8, $this->physics),
        'a_secondary' => $book($this->schoolA, $year10, $this->math),
        'a_inactive' => $book($this->schoolA, $year8, $this->math, false),
        'c_math' => $book($this->schoolC, $year8, $this->math),
    ];

    foreach ([...$this->shown, ...$this->hidden] as $record) {
        Storage::disk('local')->put($record->file_path, '%PDF-1.4'.str_repeat('x', 1016));
    }

    $link = fn (School $school, string $stage, ?int $year = null): SchoolLink => SchoolLink::factory()->create([
        'school_id' => $school->id,
        'country' => $school->country,
        'grade_level_id' => Shelf::stageId($stage),
        'school_year_id' => $year,
    ]);

    $this->shownLinks = [$link($this->schoolA, 'preparatory'), $link($this->schoolA, 'preparatory', $year8), $link($this->schoolB, 'preparatory')];
    $this->hiddenLinks = [
        $link($this->schoolA, 'secondary'),
        $link($this->schoolC, 'preparatory'),
        SchoolLink::factory()->general($this->schoolA->country)->create(),
    ];
});

function teacherShelfProfile(Workspace $workspace, User $user, string $status): TeacherProfile
{
    $profile = app(WorkspaceContext::class)->forWorkspace($workspace, fn () => TeacherProfile::factory()->create([
        'workspace_id' => $workspace->getKey(),
        'user_id' => $user->getKey(),
        'approval_status' => $status,
    ]));

    DB::table('teacher_profile_grade_level')->insert(['teacher_profile_id' => $profile->id, 'grade_level_id' => Shelf::stageId('preparatory')]);
    DB::table('teacher_profile_subject')->insert(['teacher_profile_id' => $profile->id, 'subject_id' => test()->math->id]);

    return $profile;
}

function teacherShelfLink(TeacherProfile $profile, School ...$schools): void
{
    foreach ($schools as $school) {
        DB::table('school_teacher')->insert(['teacher_profile_id' => $profile->id, 'school_id' => $school->id]);
    }
}

/** @return list<string> */
function teacherShelfBookUuids(array $shelf): array
{
    return collect($shelf['schools'])->flatMap(fn (array $school) => collect($school['books'])->pluck('uuid'))->sort()->values()->all();
}

it('shows an approved teacher the books and links of their stages and subjects in each of their schools', function (): void {
    Sanctum::actingAs($this->teacher);

    $shelf = $this->getJson('/api/v1/books')->assertOk()->json('data');

    expect($shelf['audience'])->toBe('teacher')
        ->and($shelf['state'])->toBe('ready')
        ->and(collect($shelf['schools'])->pluck('uuid')->sort()->values()->all())
        ->toBe(collect([$this->schoolA->uuid, $this->schoolB->uuid])->sort()->values()->all())
        // A book with no subject is on the shelf (US7-2).
        ->and(teacherShelfBookUuids($shelf))->toBe(collect($this->shown)->pluck('uuid')->sort()->values()->all())
        ->and(collect($shelf['schools'])->flatMap(fn (array $school) => collect($school['links'])->pluck('uuid'))->sort()->values()->all())
        ->toBe(collect($this->shownLinks)->pluck('uuid')->sort()->values()->all())
        ->and($shelf['general_links'])->toBe([]);

    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('books_available', true);
});

it('opens a PDF of the teacher\'s shelf, and refuses every other with the one 404', function (): void {
    Sanctum::actingAs($this->teacher);

    $this->get('/api/v1/books/'.$this->shown['a_none']->uuid.'/file')->assertOk();
    $this->get('/api/v1/books/'.$this->shown['b_math']->uuid.'/file')->assertOk();

    $unknown = $this->getJson('/api/v1/books/00000000-0000-0000-0000-000000000000/file')->assertNotFound()->json('message');

    foreach ($this->hidden as $record) {
        expect($this->getJson('/api/v1/books/'.$record->uuid.'/file')->assertNotFound()->json('message'))->toBe($unknown);
    }
});

it('offers nothing to a teacher who is not approved, and refuses the PDF', function (string $status): void {
    $this->profile->forceFill(['approval_status' => $status])->saveQuietly();
    Sanctum::actingAs($this->teacher);

    $this->getJson('/api/v1/books')->assertOk()
        ->assertJsonPath('data.state', 'not_offered')
        ->assertJsonPath('data.audience', 'teacher')
        ->assertJsonPath('data.schools', []);
    $this->getJson('/api/v1/books/'.$this->shown['a_math']->uuid.'/file')->assertNotFound();
    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('books_available', false);
})->with([TeacherProfile::STATUS_PENDING, TeacherProfile::STATUS_REJECTED, TeacherProfile::STATUS_SUSPENDED]);

it('asks an approved teacher with no school to name one', function (): void {
    DB::table('school_teacher')->where('teacher_profile_id', $this->profile->id)->delete();
    Sanctum::actingAs($this->teacher);

    $this->getJson('/api/v1/books')->assertOk()
        ->assertJsonPath('data.state', 'needs_school')
        ->assertJsonPath('data.schools', []);
    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('books_available', true);
});

it('keeps the shelf for a co-teacher whose current workspace is not the profile\'s', function (): void {
    [$other] = $this->createWorkspaceWithOwner();
    $this->addWorkspaceMember($other, Roles::TEACHER, $this->teacher);
    $this->setCurrentWorkspace($other, $this->teacher);

    Sanctum::actingAs($this->teacher->refresh());

    $shelf = $this->getJson('/api/v1/books')->assertOk()->json('data');

    expect($shelf['state'])->toBe('ready')
        ->and(teacherShelfBookUuids($shelf))->toBe(collect($this->shown)->pluck('uuid')->sort()->values()->all());
    $this->get('/api/v1/books/'.$this->shown['a_math']->uuid.'/file')->assertOk();
});

it('offers nothing to an assistant with no teacher profile', function (): void {
    $assistant = $this->addWorkspaceMember($this->workspace, Roles::ASSISTANT_TEACHER);
    Sanctum::actingAs($assistant);

    $this->getJson('/api/v1/books')->assertOk()->assertJsonPath('data.state', 'not_offered');
    $this->getJson('/api/v1/books/'.$this->shown['a_math']->uuid.'/file')->assertNotFound();
    $this->getJson('/api/v1/teacher/schools')->assertForbidden();
});

it('never puts the teacher\'s schools on the public teacher page', function (): void {
    $this->workspace->forceFill(['participates_in_marketplace' => true])->save();
    $this->profile->forceFill(['is_publicly_listed' => true])->saveQuietly();
    $this->asGuest();

    $body = $this->getJson('/api/v1/marketplace/teachers/'.$this->profile->uuid)->assertOk()->getContent();

    expect($body)->not->toContain($this->schoolA->uuid)
        ->and($body)->not->toContain($this->schoolB->uuid)
        ->and($body)->not->toContain('"schools"');
});

it('saves «مدارسي» while the profile is under review, and keeps a hidden school already named', function (): void {
    $this->profile->forceFill(['approval_status' => TeacherProfile::STATUS_PENDING])->saveQuietly();
    $this->schoolB->forceFill(['is_active' => false])->save();
    Sanctum::actingAs($this->teacher);

    $this->getJson('/api/v1/teacher/schools')->assertOk()->assertJsonCount(2, 'data');

    // Keep the hidden B, add the visible C, drop A.
    $saved = $this->putJson('/api/v1/teacher/schools', [
        'school_uuids' => [$this->schoolB->uuid, $this->schoolC->uuid],
    ])->assertOk()->json('data');

    expect(collect($saved)->pluck('uuid')->sort()->values()->all())
        ->toBe(collect([$this->schoolB->uuid, $this->schoolC->uuid])->sort()->values()->all())
        ->and(collect($saved)->firstWhere('uuid', $this->schoolB->uuid)['is_active'])->toBeFalse();

    // A hidden school NOT already named is refused, and nothing changes.
    $this->schoolA->forceFill(['is_active' => false])->save();
    $this->putJson('/api/v1/teacher/schools', ['school_uuids' => [$this->schoolA->uuid]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('school_uuids');
    expect(DB::table('school_teacher')->where('teacher_profile_id', $this->profile->id)->count())->toBe(2);

    // An empty list removes every school.
    $this->putJson('/api/v1/teacher/schools', ['school_uuids' => []])->assertOk()->assertJsonPath('data', []);
});

it('refuses «مدارسي» to an account with no teacher profile', function (): void {
    $student = User::factory()->create(['platform_role' => PlatformRole::Student]);
    Sanctum::actingAs($student);

    $this->getJson('/api/v1/teacher/schools')->assertForbidden();
    $this->putJson('/api/v1/teacher/schools', ['school_uuids' => []])->assertForbidden();
});
