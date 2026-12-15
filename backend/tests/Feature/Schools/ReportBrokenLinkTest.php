<?php

declare(strict_types=1);

use App\Modules\Schools\Models\School;
use App\Modules\Schools\Models\SchoolLink;
use App\Modules\Schools\Models\SchoolLinkReport;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SchoolShelfFixtures as Shelf;

/*
| Spec 041 · US2 — «اللينك مش شغال» (FR-018 · T041).
|
| One OPEN report per reader per link, kept by the engine (`open_key` in a
| unique index), and every refusal is the file door's one 404 (A11).
*/

beforeEach(function (): void {
    Shelf::requireZz();

    $this->school = School::factory()->withStages('secondary')->create();
    $this->link = SchoolLink::factory()->create([
        'school_id' => $this->school->id,
        'country' => 'ZZ',
        'grade_level_id' => Shelf::stageId('secondary'),
    ]);
    $this->student = Shelf::student('year-11', $this->school);
});

function reportLink(SchoolLink|string $link): TestResponse
{
    $uuid = $link instanceof SchoolLink ? $link->uuid : $link;

    return test()->postJson("/api/v1/books/links/{$uuid}/report");
}

function openReports(SchoolLink $link): int
{
    return SchoolLinkReport::query()
        ->where('school_link_id', $link->id)
        ->where('open_key', SchoolLinkReport::OPEN)
        ->count();
}

it('opens one report on a double tap', function (): void {
    Sanctum::actingAs($this->student);

    reportLink($this->link)->assertCreated();
    reportLink($this->link)->assertOk();

    expect(openReports($this->link))->toBe(1);
});

it('counts one open report per reader', function (): void {
    Sanctum::actingAs($this->student);
    reportLink($this->link)->assertCreated();

    Sanctum::actingAs(Shelf::student('year-11', $this->school));
    reportLink($this->link)->assertCreated();

    expect(openReports($this->link))->toBe(2);
});

it('takes a new report once the last one was resolved', function (): void {
    Sanctum::actingAs($this->student);
    reportLink($this->link)->assertCreated();

    SchoolLinkReport::query()->update(['open_key' => null, 'resolved_at' => now()]);

    reportLink($this->link)->assertCreated();
    expect(openReports($this->link))->toBe(1);
});

it('takes a report on a general link of the reader\'s own country', function (): void {
    $general = SchoolLink::factory()->general('ZZ')->create();
    Sanctum::actingAs($this->student);

    reportLink($general)->assertCreated();
});

it('refuses a link that is not on the reader\'s shelf with the one 404', function (Closure $arrange): void {
    Sanctum::actingAs($this->student);
    $unknown = reportLink('00000000-0000-0000-0000-000000000000')->assertNotFound();

    [$reader, $link] = $arrange->call($this);
    Sanctum::actingAs($reader);

    expect(reportLink($link)->assertNotFound()->json('message'))->toBe($unknown->json('message'));
    expect(SchoolLinkReport::query()->count())->toBe(0);
})->with([
    'another school\'s link' => [fn (): array => [
        $this->student,
        SchoolLink::factory()->create([
            'school_id' => School::factory()->withStages('secondary')->create()->id,
            'country' => 'ZZ',
            'grade_level_id' => Shelf::stageId('secondary'),
        ]),
    ]],
    'another country\'s general link' => [fn (): array => [$this->student, SchoolLink::factory()->general('QA')->create()]],
    'a reader the shelf is not offered to' => [
        fn (): array => [Shelf::student('year-11', $this->school, country: 'EG'), $this->link],
    ],
]);
