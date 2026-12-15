<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Marketplace\Models\SchoolYearTrack;
use App\Modules\Schools\Models\School;
use App\Modules\Schools\Models\SchoolBook;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SchoolShelfFixtures as Shelf;

/*
| Spec 041 · US2 — `GET /books/{book}/file`, the bytes PDF.js reads (T039).
|
| ⚠️ EVERY REFUSAL IS THE SAME 404 (research A11): missing, not yours, hidden.
| A 403 for «exists but not yours» would confirm which uuids are books, so each
| refusal below is compared against the unknown-uuid answer itself.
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
    // 1 KB that starts like a PDF — enough for a 100-byte range.
    Storage::disk('local')->put($this->book->file_path, '%PDF-1.4'.str_repeat('x', 1016));

    $this->student = Shelf::student('year-11', $this->school, $this->science->id);
});

function bookFileUrl(string $uuid): string
{
    return "/api/v1/books/{$uuid}/file";
}

it('serves the student their own book, privately, with the file name as its ETag', function (): void {
    Sanctum::actingAs($this->student);

    $response = $this->get(bookFileUrl($this->book->uuid))->assertOk();

    $cache = (string) $response->headers->get('Cache-Control');

    expect($response->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($cache)->toContain('private')
        ->and($cache)->toContain('no-cache')
        ->and($cache)->not->toContain('public')
        ->and($response->headers->get('ETag'))->toBe('"'.pathinfo($this->book->file_path, PATHINFO_FILENAME).'"')
        // A1: PDF.js reads the bytes with fetch; a sandbox CSP would only get in the way.
        ->and($response->headers->has('Content-Security-Policy'))->toBeFalse();
});

it('answers a byte range with 206, so PDF.js draws page one before the file ends', function (): void {
    Sanctum::actingAs($this->student);

    $response = $this->get(bookFileUrl($this->book->uuid), ['Range' => 'bytes=0-99']);

    $response->assertStatus(206);
    expect($response->headers->get('Content-Range'))->toBe('bytes 0-99/1024')
        ->and($response->headers->get('Content-Length'))->toBe('100');
});

it('refuses every book that is not on the reader\'s shelf with the one 404', function (Closure $arrange): void {
    Sanctum::actingAs($this->student);
    $unknown = $this->getJson(bookFileUrl('00000000-0000-0000-0000-000000000000'))->assertNotFound();

    [$reader, $book] = $arrange->call($this);
    Sanctum::actingAs($reader);

    $refused = $this->getJson(bookFileUrl($book->uuid))->assertNotFound();

    expect($refused->json('message'))->toBe($unknown->json('message'));
})->with([
    'another track' => [function (): array {
        $literary = SchoolYearTrack::factory()->create(['school_year_id' => $this->year11]);

        return [Shelf::student('year-11', $this->school, $literary->id), $this->book];
    }],
    'another school' => [function (): array {
        $other = School::factory()->withStages('secondary')->create();

        return [Shelf::student('year-11', $other, $this->science->id), $this->book];
    }],
    'another year' => [fn (): array => [Shelf::student('year-10', $this->school), $this->book]],
    'a hidden book' => [function (): array {
        $this->book->update(['is_active' => false]);

        return [$this->student, $this->book];
    }],
    'a country where the school is not asked' => [
        fn (): array => [Shelf::student('year-11', $this->school, $this->science->id, 'EG'), $this->book],
    ],
    'an account with no student profile' => [fn (): array => [User::factory()->create(['country' => 'ZZ']), $this->book]],
    'a book whose file is gone' => [function (): array {
        Storage::disk('local')->delete($this->book->file_path);

        return [$this->student, $this->book];
    }],
]);

it('serves the admin any book, a hidden one included', function (): void {
    $this->book->update(['is_active' => false]);
    Sanctum::actingAs(User::factory()->superAdmin()->create());

    $this->get(bookFileUrl($this->book->uuid))->assertOk();
});
