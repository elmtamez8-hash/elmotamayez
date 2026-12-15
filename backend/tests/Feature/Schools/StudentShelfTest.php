<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Marketplace\Models\SchoolYearTrack;
use App\Modules\Marketplace\Models\Subject;
use App\Modules\Schools\Models\School;
use App\Modules\Schools\Models\SchoolBook;
use App\Modules\Schools\Models\SchoolLink;
use App\Modules\Schools\Models\SchoolSuggestion;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SchoolShelfFixtures as Shelf;

/*
| Spec 041 · US2 — `GET /books`, the student's shelf (T038).
|
| ⚠️ UUIDS, NEVER ARABIC: `getContent()` escapes non-ASCII (`testing.md`), and
| every assertion here is about WHICH rows came back and in what order.
*/

beforeEach(function (): void {
    Shelf::requireZz();

    $this->school = School::factory()->withStages('secondary')->create();
    $this->year11 = Shelf::yearId('year-11');
    $this->secondary = Shelf::stageId('secondary');
    $this->science = SchoolYearTrack::factory()->create(['school_year_id' => $this->year11]);
    $this->literary = SchoolYearTrack::factory()->create(['school_year_id' => $this->year11]);
});

/** @param  array<string, mixed>  $attributes */
function shelfLink(School $school, array $attributes = []): SchoolLink
{
    return SchoolLink::factory()->create([
        'school_id' => $school->getKey(),
        'country' => $school->country,
        'grade_level_id' => Shelf::stageId('secondary'),
        ...$attributes,
    ]);
}

/** @return array<string, mixed> */
function readShelf(): array
{
    return test()->getJson('/api/v1/books')->assertOk()->json('data');
}

it('shows a science student the science link, the trackless one, the stage link and the general link — in that order', function (): void {
    $student = Shelf::student('year-11', $this->school, $this->science->id);

    $stage = shelfLink($this->school, ['sort_order' => 0]);
    $yearAll = shelfLink($this->school, ['school_year_id' => $this->year11, 'sort_order' => 2]);
    $yearScience = shelfLink($this->school, [
        'school_year_id' => $this->year11,
        'school_year_track_id' => $this->science->id,
        'sort_order' => 1,
    ]);
    $general = SchoolLink::factory()->general('ZZ')->create();

    // Never shown to this student.
    shelfLink($this->school, ['school_year_id' => $this->year11, 'school_year_track_id' => $this->literary->id]);
    shelfLink($this->school, ['school_year_id' => Shelf::yearId('year-10')]);
    shelfLink($this->school, ['grade_level_id' => Shelf::stageId('preparatory')]);
    shelfLink(School::factory()->withStages('secondary')->create(), ['school_year_id' => $this->year11]);
    SchoolLink::factory()->general('QA')->create();

    Sanctum::actingAs($student);
    $shelf = readShelf();

    expect($shelf['state'])->toBe('ready')
        ->and($shelf['schools'])->toHaveCount(1)
        ->and($shelf['schools'][0]['uuid'])->toBe($this->school->uuid)
        ->and(array_column($shelf['schools'][0]['links'], 'uuid'))
        ->toBe([$yearScience->uuid, $yearAll->uuid, $stage->uuid])
        ->and(array_column($shelf['schools'][0]['links'], 'scope'))->toBe(['year', 'year', 'stage'])
        ->and($shelf['schools'][0]['links'][0]['track_name'])->toBe($this->science->name)
        ->and($shelf['schools'][0]['links'][1]['track_name'])->toBeNull()
        ->and(array_column($shelf['general_links'], 'uuid'))->toBe([$general->uuid]);
});

it('lists the books of the student\'s school, year and track only — with no file path', function (): void {
    $student = Shelf::student('year-11', $this->school, $this->science->id);
    $subject = Subject::query()->firstOrFail();

    $mine = SchoolBook::factory()->create([
        'school_id' => $this->school->id,
        'school_year_id' => $this->year11,
        'school_year_track_id' => $this->science->id,
        'subject_id' => $subject->id,
        'sort_order' => 1,
    ]);
    $trackless = SchoolBook::factory()->create([
        'school_id' => $this->school->id,
        'school_year_id' => $this->year11,
        'sort_order' => 0,
    ]);

    SchoolBook::factory()->create([
        'school_id' => $this->school->id,
        'school_year_id' => $this->year11,
        'school_year_track_id' => $this->literary->id,
    ]);
    SchoolBook::factory()->create(['school_id' => $this->school->id, 'school_year_id' => $this->year11, 'is_active' => false]);
    SchoolBook::factory()->create(['school_id' => $this->school->id, 'school_year_id' => Shelf::yearId('year-10')]);
    SchoolBook::factory()->create(['school_year_id' => $this->year11]);

    Sanctum::actingAs($student);
    $response = $this->getJson('/api/v1/books')->assertOk();
    $books = $response->json('data.schools.0.books');

    expect(array_column($books, 'uuid'))->toBe([$trackless->uuid, $mine->uuid])
        ->and($books[1]['subject_name'])->toBe($subject->name)
        ->and($books[1]['track_name'])->toBe($this->science->name)
        ->and($books[1]['size_bytes'])->toBe(1024)
        ->and($books[1])->not->toHaveKey('file_path')
        ->and($response->getContent())->not->toContain('school-books/');
});

it('keeps a hidden school on the shelf of a student linked to it', function (): void {
    $this->school->update(['is_active' => false]);
    $link = shelfLink($this->school);

    Sanctum::actingAs(Shelf::student('year-11', $this->school, $this->science->id));

    expect(array_column(readShelf()['schools'][0]['links'], 'uuid'))->toBe([$link->uuid]);
});

it('asks a student whose year left their school\'s stages for a school, and still shows the general links', function (): void {
    $prep = School::factory()->withStages('preparatory')->create();
    shelfLink($prep, ['grade_level_id' => Shelf::stageId('preparatory')]);
    $general = SchoolLink::factory()->general('ZZ')->create();

    Sanctum::actingAs(Shelf::student('year-11', $prep));
    $shelf = readShelf();

    expect($shelf['state'])->toBe('needs_school')
        ->and($shelf['schools'])->toBe([])
        ->and(array_column($shelf['general_links'], 'uuid'))->toBe([$general->uuid]);
});

it('answers not_offered, with an empty shelf, outside a required country', function (): void {
    shelfLink($this->school);

    Sanctum::actingAs(Shelf::student('year-11', $this->school, country: 'EG'));

    expect(readShelf())->toBe([
        'audience' => 'student',
        'state' => 'not_offered',
        'schools' => [],
        'general_links' => [],
    ]);
});

it('answers not_offered to an account with no student profile', function (): void {
    Sanctum::actingAs(User::factory()->create(['country' => 'ZZ']));

    expect(readShelf()['state'])->toBe('not_offered');
});

it('tells a student with no school whether their suggestion is still waiting', function (): void {
    $student = Shelf::student('year-11', null);
    Sanctum::actingAs($student);

    expect(readShelf()['state'])->toBe('needs_school');

    SchoolSuggestion::factory()->create([
        'student_user_id' => $student->id,
        'pending_student_user_id' => $student->id,
    ]);

    expect(readShelf()['state'])->toBe('suggestion_pending');
});

it('shows a student with no track only the trackless items, and asks for the track', function (): void {
    $trackless = shelfLink($this->school, ['school_year_id' => $this->year11]);
    shelfLink($this->school, ['school_year_id' => $this->year11, 'school_year_track_id' => $this->science->id]);
    $book = SchoolBook::factory()->create(['school_id' => $this->school->id, 'school_year_id' => $this->year11]);
    SchoolBook::factory()->create([
        'school_id' => $this->school->id,
        'school_year_id' => $this->year11,
        'school_year_track_id' => $this->science->id,
    ]);

    // A track of ANOTHER year is no track at all.
    $foreign = SchoolYearTrack::factory()->create(['school_year_id' => Shelf::yearId('year-10')]);
    Sanctum::actingAs(Shelf::student('year-11', $this->school, $foreign->id));
    $shelf = readShelf();

    expect($shelf['state'])->toBe('needs_track')
        ->and(array_column($shelf['schools'][0]['links'], 'uuid'))->toBe([$trackless->uuid])
        ->and(array_column($shelf['schools'][0]['books'], 'uuid'))->toBe([$book->uuid]);
});

it('shows a student with a stage and no year the stage links only, and asks for the year', function (): void {
    $stage = shelfLink($this->school);
    shelfLink($this->school, ['school_year_id' => $this->year11]);
    SchoolBook::factory()->create(['school_id' => $this->school->id, 'school_year_id' => $this->year11]);

    Sanctum::actingAs(Shelf::student(null, $this->school, stageSlug: 'secondary'));
    $shelf = readShelf();

    expect($shelf['state'])->toBe('needs_year')
        ->and(array_column($shelf['schools'][0]['links'], 'uuid'))->toBe([$stage->uuid])
        ->and($shelf['schools'][0]['books'])->toBe([]);
});

it('reads thirty items for the price of one', function (): void {
    $subject = Subject::query()->firstOrFail();

    $measure = function (int $items) use ($subject): int {
        $school = School::factory()->withStages('secondary')->create();

        foreach (range(1, $items) as $ignored) {
            shelfLink($school, ['school_year_id' => $this->year11, 'school_year_track_id' => $this->science->id]);
            shelfLink($school);
            SchoolBook::factory()->create([
                'school_id' => $school->id,
                'school_year_id' => $this->year11,
                'school_year_track_id' => $this->science->id,
                'subject_id' => $subject->id,
            ]);
        }

        Sanctum::actingAs(Shelf::student('year-11', $school, $this->science->id));

        // Warmed until STEADY (`testing.md`): settings and the year map are
        // cached after their first read, and one warm-up is not always that.
        foreach (range(1, 3) as $ignored) {
            $this->getJson('/api/v1/books')->assertOk();
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $count = count($this->getJson('/api/v1/books')->assertOk()->json('data.schools.0.books'));
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        expect($count)->toBe($items);

        return $queries;
    };

    expect($measure(30))->toBe($measure(1));
});
