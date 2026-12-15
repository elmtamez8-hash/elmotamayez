<?php

declare(strict_types=1);

use App\Modules\Media\Actions\DeleteMediaAsset;
use App\Modules\Media\Enums\MediaKind;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Tenancy\Support\Roles;
use App\Modules\Whiteboard\Jobs\PruneBoardFilesJob;
use App\Modules\Whiteboard\Models\Board;
use App\Modules\Whiteboard\Models\BoardPage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;

/*
| The nightly file sweep reads a board's page scenes ONCE, and again only when
| something could have made one of its files unused since:
|
|  - a page's scene was saved (`SaveBoardScene`) or a page deleted
|    (`DeleteBoardPage`) — both clear `boards.files_checked_through`;
|  - a file has grown old enough to be judged since the last look — the stamp is
|    the age cutoff that look used, so a file created after it is still owed one.
|
| Anything else that drops a page's reference to a file would have to clear the
| stamp too; at the time of writing those two are the only writers of an
| existing page's `scene`, and `background_asset_id` is set only when a page is
| created.
*/

beforeEach(function (): void {
    Storage::fake((string) config('media.disk'));

    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($this->workspace, $this->owner);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->workspace->getKey());
    $this->teacher = $this->addWorkspaceMember($this->workspace, Roles::TEACHER);
    $this->setCurrentWorkspace($this->workspace, $this->owner);

    $this->board = Board::factory()->withPages(2)->create([
        'workspace_id' => $this->workspace->getKey(), 'owner_user_id' => $this->teacher->getKey(),
    ]);
    [$this->first, $this->second] = BoardPage::query()->withoutWorkspaceScope()
        ->where('board_id', $this->board->id)->orderBy('position')->get()->all();
    $this->tab = (string) Str::uuid();

    $this->setCurrentWorkspace($this->workspace, $this->teacher);
    app()->forgetScopedInstances();
    Sanctum::actingAs($this->teacher);

    $this->old = now()->subDays(PruneBoardFilesJob::IDLE_DAYS + 1);
});

function wbSweepPicture(Board $board, mixed $createdAt): MediaAsset
{
    $path = 'media/'.Str::uuid().'.png';
    Storage::disk((string) config('media.disk'))->put($path, 'png-bytes');

    return MediaAsset::factory()->create([
        'workspace_id' => $board->workspace_id, 'owner_type' => Board::class, 'owner_id' => $board->getKey(),
        'kind' => MediaKind::Document, 'mime_type' => 'image/png', 'original_filename' => 'a.png',
        'provider_asset_id' => $path, 'created_at' => $createdAt,
    ]);
}

function wbSweepName(BoardPage $page, MediaAsset ...$assets): void
{
    DB::table('board_pages')->where('id', $page->id)->update([
        'scene' => json_encode(['v' => 1, 'elements' => [], 'appState' => [], 'fileIds' => array_map(fn (MediaAsset $a): string => (string) $a->uuid, $assets)]),
    ]);
}

function wbSweepIdle(Board $board, mixed $since): void
{
    DB::table('boards')->where('id', $board->id)->update(['updated_at' => $since]);
}

function wbSweepRun(): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    (new PruneBoardFilesJob)->handle(app(DeleteMediaAsset::class));
    $scenes = collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains((string) $q['query'], 'from "board_pages"'))->count();
    DB::disableQueryLog();

    return $scenes;
}

function wbSweepLeft(): array
{
    return MediaAsset::query()->withoutWorkspaceScope()->pluck('id')->all();
}

it('does not read an idle board\'s scenes again when nothing changed', function (): void {
    $named = wbSweepPicture($this->board, $this->old);
    wbSweepName($this->first, $named);
    wbSweepIdle($this->board, $this->old);

    $first = wbSweepRun();
    $second = wbSweepRun();

    expect($first)->toBeGreaterThan(0)
        ->and($second)->toBe(0)
        ->and(wbSweepLeft())->toContain($named->id);
});

it('still sweeps a file that grew old after the last look', function (): void {
    $named = wbSweepPicture($this->board, $this->old);
    $young = wbSweepPicture($this->board, now()->subDay()); // uploaded, never placed
    wbSweepName($this->first, $named);
    wbSweepIdle($this->board, $this->old);

    wbSweepRun();
    expect(wbSweepLeft())->toContain($young->id);

    $this->travel(PruneBoardFilesJob::IDLE_DAYS)->days();
    wbSweepRun();

    expect(wbSweepLeft())->toContain($named->id)->not->toContain($young->id);
});

it('sweeps a file again after the page naming it is deleted', function (): void {
    $kept = wbSweepPicture($this->board, $this->old);
    $onSecond = wbSweepPicture($this->board, $this->old);
    wbSweepName($this->first, $kept);
    wbSweepName($this->second, $onSecond);
    wbSweepIdle($this->board, $this->old);

    wbSweepRun();
    expect(wbSweepLeft())->toContain($onSecond->id);

    $this->postJson('/api/v1/boards/'.$this->board->uuid.'/lock', ['tab' => $this->tab])->assertOk();
    $this->deleteJson('/api/v1/boards/'.$this->board->uuid.'/pages/'.$this->second->uuid, ['tab' => $this->tab])->assertNoContent();
    wbSweepIdle($this->board, $this->old); // as if the deletion was days ago

    wbSweepRun();

    expect(wbSweepLeft())->toContain($kept->id)->not->toContain($onSecond->id);
});

it('sweeps a file again after a save takes it off its page', function (): void {
    $kept = wbSweepPicture($this->board, $this->old);
    $removed = wbSweepPicture($this->board, $this->old);
    wbSweepName($this->first, $kept, $removed);
    wbSweepIdle($this->board, $this->old);

    wbSweepRun();
    expect(wbSweepLeft())->toContain($removed->id);

    $this->postJson('/api/v1/boards/'.$this->board->uuid.'/lock', ['tab' => $this->tab])->assertOk();
    $version = (int) DB::table('board_pages')->where('id', $this->first->id)->value('version');
    $this->putJson('/api/v1/boards/'.$this->board->uuid.'/pages/'.$this->first->uuid.'/scene', [
        'tab' => $this->tab, 'version' => $version, 'client_rev' => 1,
        'scene' => json_encode(['v' => 1, 'elements' => [], 'appState' => [], 'fileIds' => [(string) $kept->uuid]]),
    ])->assertOk();

    $this->travel(PruneBoardFilesJob::IDLE_DAYS + 1)->days();
    wbSweepRun();

    expect(wbSweepLeft())->toContain($kept->id)->not->toContain($removed->id);
});

it('looks again at a board whose last look never finished', function (): void {
    $unused = wbSweepPicture($this->board, $this->old);
    wbSweepIdle($this->board, $this->old);

    // What a run killed between the claim and the promotion leaves behind.
    DB::table('boards')->where('id', $this->board->id)->update(['files_checked_through' => PruneBoardFilesJob::CLAIMED]);

    expect(wbSweepRun())->toBeGreaterThan(0)
        ->and(wbSweepLeft())->not->toContain($unused->id);
});
