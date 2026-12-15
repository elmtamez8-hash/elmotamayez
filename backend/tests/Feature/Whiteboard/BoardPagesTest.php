<?php

declare(strict_types=1);

use App\Modules\Media\Enums\MediaAssetStatus;
use App\Modules\Media\Enums\MediaKind;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Tenancy\Support\PlatformSettings;
use App\Modules\Tenancy\Support\Roles;
use App\Modules\Whiteboard\Actions\AddBoardPage;
use App\Modules\Whiteboard\Actions\DeleteBoardPage;
use App\Modules\Whiteboard\Models\Board;
use App\Modules\Whiteboard\Models\BoardPage;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;

/*
| Spec 039 · US3 — add, copy, reorder and delete pages. Every one starts with the
| board's row gate, so the page ceiling and the positions hold under a race.
*/

beforeEach(function (): void {
    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($this->workspace, $this->owner);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->workspace->getKey());
    $this->teacher = $this->addWorkspaceMember($this->workspace, Roles::TEACHER);
    $this->setCurrentWorkspace($this->workspace, $this->owner);

    $this->board = Board::factory()->withPages(3)->create([
        'workspace_id' => $this->workspace->getKey(), 'owner_user_id' => $this->teacher->getKey(),
    ]);
    $this->tab = (string) Str::uuid();

    $this->setCurrentWorkspace($this->workspace, $this->teacher);
    app()->forgetScopedInstances();
    Sanctum::actingAs($this->teacher);
    $this->postJson('/api/v1/boards/'.$this->board->uuid.'/lock', ['tab' => $this->tab])->assertOk();
});

/** @return list<string> the board's page uuids in position order */
function wbOrder(): array
{
    return DB::table('board_pages')->where('board_id', test()->board->id)->orderBy('position')->pluck('uuid')->map(fn ($u) => (string) $u)->all();
}

function wbUrl(string $suffix = ''): string
{
    return '/api/v1/boards/'.test()->board->uuid.'/pages'.$suffix;
}

it('adds a blank page after the one named, and copies a page with its frame renamed', function (): void {
    [$a, $b, $c] = wbOrder();

    $added = $this->postJson(wbUrl(), ['tab' => $this->tab, 'after' => $a])->assertCreated();
    expect(wbOrder())->toBe([$a, $added->json('uuid'), $b, $c]);

    $copy = $this->postJson(wbUrl(), ['tab' => $this->tab, 'duplicate_of' => $c])->assertCreated();
    $scene = json_decode((string) $copy->json('scene'), true);

    expect(wbOrder())->toHaveCount(5)
        ->and(wbOrder()[4])->toBe($copy->json('uuid'))
        ->and($scene['elements'][0]['id'])->toBe('frame:'.$copy->json('uuid'))
        ->and(DB::table('boards')->where('id', $this->board->id)->value('pages_count'))->toBe(5);
});

it('reorders to exactly the order sent, with no position ever bound below zero', function (): void {
    [$a, $b, $c] = wbOrder();
    $bound = [];
    DB::beforeExecuting(function (string $sql, array $bindings) use (&$bound): void {
        if (str_contains($sql, 'board_pages SET position')) {
            $bound = [...$bound, ...array_filter($bindings, 'is_int')];
        }
    });

    $this->putJson(wbUrl('/order'), ['tab' => $this->tab, 'pages' => [$c, $a, $b]])
        ->assertOk()
        ->assertJsonPath('pages.0', ['uuid' => $c, 'position' => 1]);

    expect(wbOrder())->toBe([$c, $a, $b])
        ->and(min($bound))->toBeGreaterThanOrEqual(0);
});

it('refuses an order that is not every page of the board, each once', function (array $pages): void {
    $this->putJson(wbUrl('/order'), ['tab' => $this->tab, 'pages' => $pages])
        ->assertStatus(409)->assertJsonPath('code', 'pages_changed');
})->with([
    'one missing' => fn () => array_slice(wbOrder(), 0, 2),
    'one twice' => fn () => [wbOrder()[0], wbOrder()[0], wbOrder()[1]],
    'a stranger' => fn () => [...array_slice(wbOrder(), 0, 2), (string) Str::uuid()],
]);

it('deletes a page and closes the gap, and never the last page', function (): void {
    [$a, $b, $c] = wbOrder();

    $this->deleteJson(wbUrl('/'.$b), ['tab' => $this->tab])->assertNoContent();
    expect(wbOrder())->toBe([$a, $c])
        ->and(DB::table('board_pages')->where('board_id', $this->board->id)->orderBy('position')->pluck('position')->all())->toBe([1, 2]);

    $this->deleteJson(wbUrl('/'.$a), ['tab' => $this->tab])->assertNoContent();
    $this->deleteJson(wbUrl('/'.$c), ['tab' => $this->tab])->assertStatus(422)->assertJsonPath('code', 'last_page');
    expect(wbOrder())->toBe([$c]);
});

it('counts a page deleted by two requests at once only once', function (): void {
    [$a, $b, $c] = wbOrder();
    // The second request found the page before the first one deleted it.
    $stale = BoardPage::query()->where('uuid', $b)->firstOrFail();
    $this->deleteJson(wbUrl('/'.$b), ['tab' => $this->tab])->assertNoContent();

    expect(fn () => app(DeleteBoardPage::class)->handle($this->board->refresh(), $this->teacher, $this->tab, $stale))
        ->toThrow(ModelNotFoundException::class);
    expect(DB::table('boards')->where('id', $this->board->id)->value('pages_count'))->toBe(2)
        ->and(wbOrder())->toBe([$a, $c]);
});

it('puts a page added after one deleted meanwhile at the end, not first', function (): void {
    [$a, $b, $c] = wbOrder();
    $gone = BoardPage::query()->where('uuid', $b)->firstOrFail();
    DB::table('board_pages')->where('id', $gone->id)->delete();
    DB::table('boards')->where('id', $this->board->id)->decrement('pages_count');

    $page = app(AddBoardPage::class)->handle($this->board->refresh(), $this->teacher, $this->tab, $gone, null);
    expect(wbOrder())->toBe([$a, $c, $page->uuid]);
});

it('opens every page-changing transaction with the gate', function (): void {
    $firsts = [];
    $armed = false;
    Event::listen(TransactionBeginning::class, function () use (&$armed): void {
        $armed = true;
    });
    DB::listen(function (QueryExecuted $query) use (&$armed, &$firsts): void {
        if ($armed) {
            $firsts[] = $query->sql;
            $armed = false;
        }
    });
    [$a, $b] = wbOrder();

    $this->postJson(wbUrl(), ['tab' => $this->tab])->assertCreated();
    $this->putJson(wbUrl('/order'), ['tab' => $this->tab, 'pages' => array_reverse(wbOrder())])->assertOk();
    $this->deleteJson(wbUrl('/'.$b), ['tab' => $this->tab])->assertNoContent();

    expect($firsts)->toHaveCount(3);
    foreach ($firsts as $sql) {
        expect($sql)->toStartWith('UPDATE boards SET');
    }
});

it('holds the page ceiling when another add lands in the gap', function (): void {
    PlatformSettings::set('whiteboard.max_pages_per_board', 4);

    // A rival add commits between this request's checks and its gate.
    $fired = false;
    DB::beforeExecuting(function (string $sql) use (&$fired): void {
        if (! $fired && str_starts_with($sql, 'UPDATE boards SET pages_count = pages_count + ?')) {
            $fired = true;
            DB::table('boards')->where('id', $this->board->id)->increment('pages_count');
        }
    });

    $this->postJson(wbUrl(), ['tab' => $this->tab])->assertStatus(422)->assertJsonPath('code', 'too_many_pages');
    expect(BoardPage::query()->where('board_id', $this->board->id)->count())->toBe(3);
});

it('finds every page through the board — another board\'s page is a 404', function (): void {
    $other = Board::factory()->withPages(1)->create([
        'workspace_id' => $this->workspace->getKey(), 'owner_user_id' => $this->owner->getKey(),
    ]);
    $theirs = (string) DB::table('board_pages')->where('board_id', $other->id)->value('uuid');

    $this->postJson(wbUrl(), ['tab' => $this->tab, 'duplicate_of' => $theirs])->assertNotFound();
    $this->postJson(wbUrl(), ['tab' => $this->tab, 'after' => $theirs])->assertNotFound();
    $this->deleteJson(wbUrl('/'.$theirs), ['tab' => $this->tab])->assertNotFound();
    expect(DB::table('board_pages')->where('board_id', $other->id)->count())->toBe(1);
});

it('changes no page without the lock', function (): void {
    $stranger = (string) Str::uuid();

    $this->postJson(wbUrl(), ['tab' => $stranger])->assertStatus(409)->assertJsonPath('code', 'lock_lost');
    $this->putJson(wbUrl('/order'), ['tab' => $stranger, 'pages' => array_reverse(wbOrder())])->assertStatus(409);
    $this->deleteJson(wbUrl('/'.wbOrder()[0]), ['tab' => $stranger])->assertStatus(409);

    expect(BoardPage::query()->where('board_id', $this->board->id)->count())->toBe(3)
        ->and(DB::table('boards')->where('id', $this->board->id)->value('pages_count'))->toBe(3);
});

it('counts a copied page against the board\'s byte ceiling', function (): void {
    PlatformSettings::set('whiteboard.max_board_bytes', 2000);
    [$first] = wbOrder();

    // Each page is a blank of a few hundred bytes; copying one pushes the board past 2000.
    $this->postJson(wbUrl(), ['tab' => $this->tab, 'duplicate_of' => $first])->assertCreated();
    $this->postJson(wbUrl(), ['tab' => $this->tab, 'duplicate_of' => $first])->assertCreated();
    $this->postJson(wbUrl(), ['tab' => $this->tab, 'duplicate_of' => $first])->assertCreated();

    $refused = $this->postJson(wbUrl(), ['tab' => $this->tab, 'duplicate_of' => $first]);
    while ($refused->status() === 201) {
        $refused = $this->postJson(wbUrl(), ['tab' => $this->tab, 'duplicate_of' => $first]);
    }
    $refused->assertStatus(422)->assertJsonPath('code', 'board_too_large');
    expect((int) DB::table('board_pages')->where('board_id', $this->board->id)->sum('scene_bytes'))->toBeLessThanOrEqual(2000);
});

it('refuses adding or deleting a page while the board is being copied, and says why', function (): void {
    DB::update('UPDATE boards SET pending_operation = ? WHERE id = ?', ['duplicating', $this->board->id]);
    [$first] = wbOrder();

    $this->postJson(wbUrl(), ['tab' => $this->tab])->assertStatus(409)->assertJsonPath('code', 'operation_pending');
    $this->deleteJson(wbUrl('/'.$first), ['tab' => $this->tab])->assertStatus(409)->assertJsonPath('code', 'operation_pending');
});

it('opens on its first screen with `?scenes=first`: every page and version, the first three scenes only', function (): void {
    $this->postJson(wbUrl(), ['tab' => $this->tab, 'after' => wbOrder()[2]])->assertCreated();
    $this->postJson(wbUrl(), ['tab' => $this->tab, 'after' => wbOrder()[3]])->assertCreated();

    $first = $this->getJson('/api/v1/boards/'.$this->board->uuid.'?scenes=first')->assertOk()->json('pages');
    $whole = $this->getJson('/api/v1/boards/'.$this->board->uuid)->assertOk()->json('pages');

    expect(array_column($first, 'uuid'))->toBe(wbOrder())
        ->and(array_column($first, 'version'))->toBe(array_column($whole, 'version'))
        ->and(array_slice(array_column($first, 'scene'), 0, 3))->toBe(array_slice(array_column($whole, 'scene'), 0, 3))
        ->and(array_slice(array_column($first, 'scene'), 3))->toBe([null, null])
        ->and(array_filter(array_column($whole, 'scene'), 'is_null'))->toBe([]);
});

it('sends the rest of the board without the scenes the browser already holds (`?except=`)', function (): void {
    $this->postJson(wbUrl(), ['tab' => $this->tab, 'after' => wbOrder()[2]])->assertCreated();
    $this->postJson(wbUrl(), ['tab' => $this->tab, 'after' => wbOrder()[3]])->assertCreated();
    $order = wbOrder();
    // Held by uuid, never by position: a page the opening did not carry is sent whatever its place.
    $held = [$order[0], $order[2], $order[4]];

    $rest = $this->getJson('/api/v1/boards/'.$this->board->uuid.'?except='.implode(',', $held))->assertOk()->json('pages');
    $whole = $this->getJson('/api/v1/boards/'.$this->board->uuid)->assertOk()->json('pages');
    $scenes = array_column($rest, 'scene', 'uuid');
    $wholeScenes = array_column($whole, 'scene', 'uuid');

    expect(array_column($rest, 'uuid'))->toBe($order)
        ->and(array_column($rest, 'version'))->toBe(array_column($whole, 'version'))
        ->and(array_map(fn (string $uuid) => $scenes[$uuid], $held))->toBe([null, null, null])
        ->and([$scenes[$order[1]], $scenes[$order[3]]])->toBe([$wholeScenes[$order[1]], $wholeScenes[$order[3]]])
        ->and(array_filter($wholeScenes, 'is_null'))->toBe([]);
});

/*
| File mode — every page of a PDF in ONE request, each a frame naming its PDF page.
*/

/** A READY file of a board (this test's board by default). */
function wbBoardFile(string $mime = 'application/pdf', ?Board $board = null): MediaAsset
{
    $board ??= test()->board;

    return MediaAsset::factory()->create([
        'workspace_id' => $board->workspace_id, 'owner_type' => Board::class, 'owner_id' => $board->getKey(),
        'kind' => MediaKind::Document, 'mime_type' => $mime, 'original_filename' => 'lesson.pdf', 'status' => MediaAssetStatus::Ready,
    ]);
}

/** @param list<int> $screens */
function wbAddPdf(MediaAsset $file, array $screens, ?string $after = null, ?string $tab = null): TestResponse
{
    return test()->postJson(wbUrl('/pdf'), [
        'tab' => $tab ?? test()->tab, 'after' => $after, 'file' => (string) $file->uuid, 'name' => 'الدرس الأول.pdf', 'screens' => $screens,
    ]);
}

it('adds one page per PDF page in one request, in order, after the page named', function (): void {
    [$a, $b, $c] = wbOrder();
    $pdf = wbBoardFile();

    $response = wbAddPdf($pdf, [1, 2, 1], $a)->assertCreated();
    $added = array_column($response->json('data'), 'uuid');
    $frames = array_map(fn (array $page): array => json_decode((string) $page['scene'], true)['elements'][0], $response->json('data'));

    expect($added)->toHaveCount(3)
        ->and(wbOrder())->toBe([$a, ...$added, $b, $c])
        ->and(array_column($response->json('data'), 'position'))->toBe([2, 3, 4])
        ->and(array_column($frames, 'height'))->toBe([1080, 2160, 1080])
        ->and(array_column($frames, 'id'))->toBe(array_map(fn (string $u): string => 'frame:'.$u, $added))
        ->and(array_map(fn (array $f): array => $f['customData']['pdf'], $frames))->toBe([
            ['asset' => (string) $pdf->uuid, 'page' => 1, 'name' => 'الدرس الأول.pdf'],
            ['asset' => (string) $pdf->uuid, 'page' => 2, 'name' => 'الدرس الأول.pdf'],
            ['asset' => (string) $pdf->uuid, 'page' => 3, 'name' => 'الدرس الأول.pdf'],
        ])
        ->and($frames[0]['customData']['kind'])->toBe('frame')
        ->and(DB::table('boards')->where('id', $this->board->id)->value('pages_count'))->toBe(6);

    // The scene the server wrote is one the save accepts back.
    $this->putJson(wbUrl('/'.$added[1].'/scene'), [
        'tab' => $this->tab, 'version' => 1, 'client_rev' => 1, 'scene' => (string) $response->json('data.1.scene'),
    ])->assertOk();
});

it('refuses the whole file when the board has no room', function (): void {
    DB::table('boards')->where('id', $this->board->id)->update(['pages_count' => 299]);

    wbAddPdf(wbBoardFile(), [1, 1])->assertStatus(422)->assertJsonPath('code', 'too_many_pages');

    expect(BoardPage::query()->where('board_id', $this->board->id)->count())->toBe(3)
        ->and(DB::table('boards')->where('id', $this->board->id)->value('pages_count'))->toBe(299);
});

it('refuses a PDF without the lock, another board\'s PDF, and a picture', function (): void {
    $other = Board::factory()->withPages(1)->create([
        'workspace_id' => $this->workspace->getKey(), 'owner_user_id' => $this->teacher->getKey(),
    ]);

    wbAddPdf(wbBoardFile(), [1], null, (string) Str::uuid())->assertStatus(409)->assertJsonPath('code', 'lock_lost');
    expect(wbAddPdf(wbBoardFile('application/pdf', $other), [1])->status())->toBeIn([404, 422]);
    wbAddPdf(wbBoardFile('image/png'), [1])->assertStatus(422)->assertJsonPath('code', 'unknown_file');

    expect(BoardPage::query()->where('board_id', $this->board->id)->count())->toBe(3)
        ->and(DB::table('boards')->where('id', $this->board->id)->value('pages_count'))->toBe(3);
});

it('refuses a file of no page, of more than a hundred, or a page of more than twenty screens', function (array $screens, string $key): void {
    wbAddPdf(wbBoardFile(), $screens)->assertStatus(422)->assertJsonValidationErrors($key);
    expect(BoardPage::query()->where('board_id', $this->board->id)->count())->toBe(3);
})->with([
    'none' => [[], 'screens'],
    'three hundred and one' => [array_fill(0, 301, 1), 'screens'],
    'twenty-one screens' => [[1, 21], 'screens.1'],
    'zero screens' => [[0], 'screens.0'],
]);

it('opens the PDF transaction with the gate', function (): void {
    $pdf = wbBoardFile();
    $firsts = [];
    $armed = false;
    Event::listen(TransactionBeginning::class, function () use (&$armed): void {
        $armed = true;
    });
    DB::listen(function (QueryExecuted $query) use (&$armed, &$firsts): void {
        if ($armed) {
            $firsts[] = $query->sql;
            $armed = false;
        }
    });

    wbAddPdf($pdf, [1, 1])->assertCreated();

    expect($firsts)->toHaveCount(1)->and($firsts[0])->toStartWith('UPDATE boards SET pages_count');
});

it('copies a PDF page pointing at the same file and page', function (): void {
    $pdf = wbBoardFile();
    $source = wbAddPdf($pdf, [1, 1])->assertCreated()->json('data.1');

    $copy = $this->postJson(wbUrl(), ['tab' => $this->tab, 'duplicate_of' => $source['uuid']])->assertCreated();
    $frame = json_decode((string) $copy->json('scene'), true)['elements'][0];

    expect($frame['id'])->toBe('frame:'.$copy->json('uuid'))
        ->and($frame['customData']['pdf'])->toBe(['asset' => (string) $pdf->uuid, 'page' => 2, 'name' => 'الدرس الأول.pdf']);
});

it('tells the screen the board\'s page ceiling', function (): void {
    PlatformSettings::set('whiteboard.max_pages_per_board', 40);

    $this->getJson('/api/v1/boards/'.$this->board->uuid)->assertOk()->assertJsonPath('max_pages', 40);
    expect(collect($this->getJson('/api/v1/boards')->json('data'))->firstWhere('uuid', (string) $this->board->uuid)['max_pages'])->toBe(40);
});

it('renumbers a board of many pages in two statements, not one per page', function (): void {
    foreach (range(4, 40) as $position) {
        BoardPage::factory()->create(['board_id' => $this->board->id, 'workspace_id' => $this->workspace->getKey(), 'position' => $position]);
    }
    DB::table('boards')->where('id', $this->board->id)->update(['pages_count' => 40]);
    $order = array_reverse(wbOrder());
    $renumbers = 0;
    DB::listen(function (QueryExecuted $query) use (&$renumbers): void {
        if (str_contains($query->sql, 'board_pages SET position')) {
            $renumbers++;
        }
    });

    $this->putJson(wbUrl('/order'), ['tab' => $this->tab, 'pages' => $order])->assertOk();

    // park, then ONE CASE update — never the 40 single-row updates it replaced
    expect($renumbers)->toBe(2)
        ->and(wbOrder())->toBe($order)
        ->and(DB::table('board_pages')->where('board_id', $this->board->id)->orderBy('position')->pluck('position')->all())->toBe(range(1, 40));
});
