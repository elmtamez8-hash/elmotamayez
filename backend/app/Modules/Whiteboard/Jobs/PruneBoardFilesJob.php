<?php

declare(strict_types=1);

namespace App\Modules\Whiteboard\Jobs;

use App\Modules\Media\Actions\DeleteMediaAsset;
use App\Modules\Media\Enums\MediaAssetStatus;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Whiteboard\Models\Board;
use App\Modules\Whiteboard\Models\BoardPage;
use App\Shared\Traits\RunsAlone;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;

/**
 * Nightly: the files of a board that nothing uses any more, so the board's file
 * allowance (`max_board_file_bytes`) counts what it really holds.
 *
 *  - an upload never finished (pending, processing, failed) a day old;
 *  - a READY file no page names — not in any scene's text (a picture's `fileId`,
 *    a PDF frame's `asset`) and not a page background — on a board nobody has
 *    saved for `IDLE_DAYS`, the file itself as old.
 *
 * ⚠️ WHY THE BOARD MUST BE IDLE: a picture taken off a page still lives in that
 * tab's undo, and in a draft kept on the device when a save could not be sent.
 * Brought back after its file was swept, the page names a file the server refuses
 * (`unknown_file`) and the page cannot be saved. Any save touches `boards.updated_at`,
 * so a board idle this long has no live editor holding it. A board a job is copying
 * or deleting is left alone; the copy reads its files.
 *
 * No workspace context is set: every read bypasses the scope by name.
 */
class PruneBoardFilesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RunsAlone;

    public const IDLE_DAYS = 2;

    public int $timeout = 600;

    public function handle(DeleteMediaAsset $delete): void
    {
        MediaAsset::query()->withoutWorkspaceScope()
            ->where('owner_type', Board::class)
            ->where('status', '!=', MediaAssetStatus::Ready)
            ->where('created_at', '<', Carbon::now()->subDay())
            ->lazyById()
            ->each(fn (MediaAsset $asset) => $delete->handle($asset));

        $idleSince = Carbon::now()->subDays(self::IDLE_DAYS);

        Board::query()->withoutWorkspaceScope()
            ->whereNull('pending_operation')
            ->where('updated_at', '<', $idleSince)
            ->whereIn('id', MediaAsset::query()->withoutWorkspaceScope()
                ->where('owner_type', Board::class)
                ->where('status', MediaAssetStatus::Ready)
                ->where('created_at', '<', $idleSince)
                ->select('owner_id'))
            ->lazyById()
            ->each(fn (Board $board) => $this->prune($board, $idleSince, $delete));
    }

    private function prune(Board $board, Carbon $idleSince, DeleteMediaAsset $delete): void
    {
        /** @var array<string, MediaAsset> $unused uuid → asset, struck off as pages name them */
        $unused = MediaAsset::query()->withoutWorkspaceScope()
            ->where('owner_type', Board::class)
            ->where('owner_id', $board->id)
            ->where('status', MediaAssetStatus::Ready)
            ->where('created_at', '<', $idleSince)
            ->get()
            ->keyBy(fn (MediaAsset $asset): string => (string) $asset->uuid)
            ->all();

        // One page at a time: a board's scenes reach 50 MB together.
        BoardPage::query()->withoutWorkspaceScope()
            ->where('board_id', $board->id)
            ->select(['id', 'scene', 'background_asset_id'])
            ->lazyById(20)
            ->each(function (BoardPage $page) use (&$unused): bool {
                foreach ($unused as $uuid => $asset) {
                    if ($page->background_asset_id === $asset->id || str_contains((string) $page->scene, $uuid)) {
                        unset($unused[$uuid]);
                    }
                }

                return $unused !== []; // every file named: stop reading
            });

        foreach ($unused as $asset) {
            $delete->handle($asset);
        }
    }
}
