<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Identity\Models\ParentStudentRelation;
use App\Modules\Identity\Support\PlatformRole;
use App\Modules\Marketplace\Models\SchoolYearTrack;
use App\Modules\Schools\Models\School;
use App\Modules\Schools\Models\SchoolBook;
use App\Modules\Schools\Models\SchoolLink;
use App\Shared\Support\GuardianPermission;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SchoolShelfFixtures as Shelf;

/*
| Spec 041 · US6 — the guardian sees their child's books (T062).
|
| ⚠️ EVERY REFUSAL IS THE SAME 404 (research A11), compared against the answer
| for a uuid that is nobody — and each refusal fixture has a 200 control in the
| same fixture (the file is on disk, the book is on the child's shelf), so a 404
| here is the guardian rule and not a missing file.
|
| ⚠️ UUIDS, NEVER ARABIC: `getContent()` escapes non-ASCII (`testing.md`).
*/

beforeEach(function (): void {
    Shelf::requireZz();
    Storage::fake('local');

    $this->school = School::factory()->withStages('secondary')->create();
    $this->year11 = Shelf::yearId('year-11');
    $this->science = SchoolYearTrack::factory()->create(['school_year_id' => $this->year11]);

    $this->book = SchoolBook::factory()->create([
        'school_id' => $this->school->id,
        'school_year_id' => $this->year11,
        'school_year_track_id' => $this->science->id,
    ]);
    Storage::disk('local')->put($this->book->file_path, '%PDF-1.4'.str_repeat('x', 1016));

    $this->link = SchoolLink::factory()->create([
        'school_id' => $this->school->id,
        'country' => $this->school->country,
        'grade_level_id' => Shelf::stageId('secondary'),
    ]);

    $this->child = Shelf::student('year-11', $this->school, $this->science->id);
    $this->guardian = User::factory()->create(['platform_role' => PlatformRole::Parent]);
    $this->relation = ParentStudentRelation::factory()->parent()->create([
        'guardian_user_id' => $this->guardian->getKey(),
        'student_user_id' => $this->child->getKey(),
        'permissions' => GuardianPermission::values(),
    ]);
});

function childShelfUrl(string $uuid): string
{
    return '/api/v1/books/child?student='.$uuid;
}

/** The answer for a uuid that is nobody's — what every refusal must equal. */
function unknownChildAnswer(): string
{
    return (string) test()->getJson(childShelfUrl('00000000-0000-0000-0000-000000000000'))
        ->assertNotFound()
        ->json('message');
}

it('shows the guardian exactly the shelf their child sees', function (): void {
    Sanctum::actingAs($this->child);
    $own = $this->getJson('/api/v1/books')->assertOk()->json('data');

    Sanctum::actingAs($this->guardian);
    $seen = $this->getJson(childShelfUrl($this->child->uuid))->assertOk()->json('data');

    expect($seen)->toBe($own)
        ->and($seen['audience'])->toBe('student')
        ->and(collect($seen['schools'][0]['books'])->pluck('uuid')->all())->toBe([$this->book->uuid]);
});

it('answers a guardian asking /books for themselves not_offered, never their child\'s shelf', function (): void {
    Sanctum::actingAs($this->guardian);

    expect($this->getJson('/api/v1/books')->assertOk()->json('data.state'))->toBe('not_offered');
});

it('asks for the student with a 422', function (): void {
    Sanctum::actingAs($this->guardian);

    $this->getJson('/api/v1/books/child')->assertUnprocessable()->assertJsonValidationErrors('student');
});

it('refuses the shelf with the one 404 once the student withdraws `books` on /family', function (): void {
    Sanctum::actingAs($this->guardian);
    $this->getJson(childShelfUrl($this->child->uuid))->assertOk();
    $unknown = unknownChildAnswer();

    Sanctum::actingAs($this->child);
    $this->patchJson('/api/v1/family/relations/'.$this->relation->uuid, [
        'permissions' => [GuardianPermission::Attendance->value, GuardianPermission::Results->value],
    ])->assertOk();

    Sanctum::actingAs($this->guardian);

    expect($this->getJson(childShelfUrl($this->child->uuid))->assertNotFound()->json('message'))->toBe($unknown);
    $this->getJson('/api/v1/books/'.$this->book->uuid.'/file')->assertNotFound();
});

it('refuses every child who is not this guardian\'s with the one 404', function (Closure $arrange): void {
    Sanctum::actingAs($this->guardian);
    $unknown = unknownChildAnswer();

    $child = $arrange->call($this);

    expect($this->getJson(childShelfUrl($child->uuid))->assertNotFound()->json('message'))->toBe($unknown);
})->with([
    'a pending relation' => [function (): User {
        $this->relation->update(['status' => 'pending']);

        return $this->child;
    }],
    'a revoked relation' => [function (): User {
        $this->relation->update(['status' => 'revoked', 'revoked_at' => now()]);

        return $this->child;
    }],
    'another family\'s child' => [function (): User {
        $other = Shelf::student('year-11', $this->school, $this->science->id);
        ParentStudentRelation::factory()->parent()->create(['student_user_id' => $other->getKey()]);

        return $other;
    }],
]);

it('opens a PDF of the child\'s shelf, and refuses another track\'s with the one 404', function (): void {
    $literary = SchoolYearTrack::factory()->create(['school_year_id' => $this->year11]);
    $elsewhere = SchoolBook::factory()->create([
        'school_id' => $this->school->id,
        'school_year_id' => $this->year11,
        'school_year_track_id' => $literary->id,
    ]);
    Storage::disk('local')->put($elsewhere->file_path, '%PDF-1.4');

    Sanctum::actingAs($this->guardian);

    $this->get('/api/v1/books/'.$this->book->uuid.'/file')->assertOk();
    $unknown = $this->getJson('/api/v1/books/00000000-0000-0000-0000-000000000000/file')->assertNotFound();

    expect($this->getJson('/api/v1/books/'.$elsewhere->uuid.'/file')->assertNotFound()->json('message'))
        ->toBe($unknown->json('message'));
});

it('shows each of two children their own shelf, and opens either one\'s book', function (): void {
    $other = School::factory()->withStages('secondary')->create();
    $sister = Shelf::student('year-11', $other, $this->science->id);
    ParentStudentRelation::factory()->parent()->create([
        'guardian_user_id' => $this->guardian->getKey(),
        'student_user_id' => $sister->getKey(),
        'permissions' => [GuardianPermission::Books->value],
    ]);
    $hers = SchoolBook::factory()->create([
        'school_id' => $other->id,
        'school_year_id' => $this->year11,
        'school_year_track_id' => null,
    ]);
    Storage::disk('local')->put($hers->file_path, '%PDF-1.4');

    Sanctum::actingAs($this->guardian);

    expect($this->getJson(childShelfUrl($this->child->uuid))->json('data.schools.0.uuid'))->toBe($this->school->uuid)
        ->and($this->getJson(childShelfUrl($sister->uuid))->json('data.schools.0.uuid'))->toBe($other->uuid);

    $this->get('/api/v1/books/'.$this->book->uuid.'/file')->assertOk();
    $this->get('/api/v1/books/'.$hers->uuid.'/file')->assertOk();
});

it('takes a guardian\'s report on a link of their child\'s shelf, and refuses another school\'s', function (): void {
    $elsewhere = SchoolLink::factory()->create([
        'school_id' => School::factory()->withStages('secondary')->create()->id,
        'country' => 'ZZ',
        'grade_level_id' => Shelf::stageId('secondary'),
    ]);

    Sanctum::actingAs($this->guardian);

    $this->postJson('/api/v1/books/links/'.$this->link->uuid.'/report')->assertCreated();
    $this->postJson('/api/v1/books/links/'.$elsewhere->uuid.'/report')->assertNotFound();
});

it('offers «كتب أبنائي» on /auth/me while a child grants `books`, and only then', function (): void {
    Sanctum::actingAs($this->guardian);
    expect($this->getJson('/api/v1/auth/me')->assertOk()->json('books_available'))->toBeTrue();

    $this->relation->update(['permissions' => [GuardianPermission::Attendance->value]]);
    expect($this->getJson('/api/v1/auth/me')->json('books_available'))->toBeFalse();

    // A granted child outside a required country has no shelf to show either.
    $this->relation->update(['permissions' => GuardianPermission::values()]);
    $this->child->forceFill(['country' => 'EG'])->save();
    expect($this->getJson('/api/v1/auth/me')->json('books_available'))->toBeFalse();
});

it('grants books to every ACTIVE guardian on deploy, and to nobody else', function (): void {
    $active = ParentStudentRelation::factory()->parent()->create(['permissions' => ['attendance']]);
    $pending = ParentStudentRelation::factory()->pending()->create(['permissions' => ['attendance']]);
    $revoked = ParentStudentRelation::factory()->revoked()->create(['permissions' => ['attendance']]);

    $migration = require base_path('app/Modules/Identity/Database/Migrations/2026_12_15_000600_grant_books_to_active_guardians.php');
    $migration->up();

    $permissions = fn (ParentStudentRelation $row): array => json_decode(
        (string) DB::table('parent_student_relations')->where('id', $row->getKey())->value('permissions'),
        true,
    );

    expect($permissions($active))->toBe(['attendance', 'books'])
        ->and($permissions($pending))->toBe(['attendance'])
        ->and($permissions($revoked))->toBe(['attendance'])
        // Already holding it: not written twice.
        ->and(array_count_values($permissions($this->relation))['books'])->toBe(1);
});

it('then grants books to every PENDING link and every active one made since, and leaves an older removal alone', function (): void {
    $pending = ParentStudentRelation::factory()->pending()->create(['permissions' => ['attendance']]);
    $fresh = ParentStudentRelation::factory()->parent()->create(['permissions' => ['attendance']]);
    $removed = ParentStudentRelation::factory()->parent()->create(['permissions' => ['attendance']]);
    $revoked = ParentStudentRelation::factory()->revoked()->create(['permissions' => ['attendance']]);
    DB::table('parent_student_relations')->where('id', $fresh->getKey())->update(['created_at' => '2026-12-15 22:00:00']);
    // Active before the first backfill and without «books»: the student took it away.
    DB::table('parent_student_relations')->where('id', $removed->getKey())->update(['created_at' => '2026-12-01 10:00:00']);

    $migration = require base_path('app/Modules/Identity/Database/Migrations/2026_12_16_000100_grant_books_to_pending_guardians.php');
    $migration->up();

    $permissions = fn (ParentStudentRelation $row): array => json_decode(
        (string) DB::table('parent_student_relations')->where('id', $row->getKey())->value('permissions'),
        true,
    );

    expect($permissions($pending))->toBe(['attendance', 'books'])
        ->and($permissions($fresh))->toBe(['attendance', 'books'])
        ->and($permissions($removed))->toBe(['attendance'])
        ->and($permissions($revoked))->toBe(['attendance']);
});
