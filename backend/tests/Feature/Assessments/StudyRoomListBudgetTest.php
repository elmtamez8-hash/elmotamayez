<?php

declare(strict_types=1);

use App\Modules\Assessments\Models\StudyRoom;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/*
| `GET /study-rooms` — the list's cost must not grow with the page.
|
| `StudyRoomResource` reads `host` directly (no `whenLoaded`), so a list that
| forgets the eager load still renders the name — one lazy `users` read per row.
| The two assertions guard the two opposite mistakes, as on the board: the count
| catches the N+1, and only the payload catches an eager load naming `name`
| (`users` has no such column, so every name would render empty and the page
| would be one query CHEAPER).
*/

function studyRoomListQueryCount(callable $work): int
{
    DB::enableQueryLog();
    DB::flushQueryLog();

    $work();

    $count = count(DB::getQueryLog());

    DB::disableQueryLog();

    return $count;
}

it('lists the rooms at a flat cost and never with an empty host name', function (): void {
    $fx = studyRoomFixture(['easy', 'easy']);

    $makeRoom = fn (): StudyRoom => StudyRoom::factory()->create([
        'workspace_id' => $fx['workspace']->getKey(),
        'host_user_id' => $fx['student']->getKey(),
        'concept_id' => $fx['concept']->getKey(),
    ]);

    $makeRoom();

    Sanctum::actingAs($fx['student']);
    $this->asGuest();

    // Warm once: the first read of a request pays one-off lookups that the
    // comparison below must not mistake for a per-row cost.
    $this->getJson('/api/v1/study-rooms')->assertOk();

    $small = studyRoomListQueryCount(function (): void {
        $this->getJson('/api/v1/study-rooms')->assertOk()->assertJsonCount(1, 'data');
    });

    foreach (range(1, 5) as $ignored) {
        $makeRoom();
    }

    Sanctum::actingAs($fx['student']);
    $this->asGuest();

    $rows = [];

    $large = studyRoomListQueryCount(function () use (&$rows): void {
        $rows = $this->getJson('/api/v1/study-rooms')->assertOk()->json('data');
    });

    expect($rows)->toHaveCount(6)
        ->and($large)->toBe($small);

    // ⚠️ AND THE NAMES ARE THERE — the assertion the budget cannot make.
    foreach ($rows as $row) {
        expect($row['host']['uuid'])->toBe((string) $fx['student']->uuid)
            ->and(trim((string) $row['host']['name']))->not->toBe('')
            ->and($row['host']['name'])->toBe($fx['student']->name)
            // The list never carried the concept, and this change does not add it.
            ->and($row)->not->toHaveKey('concept');
    }
});
