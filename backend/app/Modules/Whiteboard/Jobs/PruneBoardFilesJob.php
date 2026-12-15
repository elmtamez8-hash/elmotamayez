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
use Illuminate\Support\Facades\DB;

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
 * ⚠️ A BOARD IS READ AGAIN ONLY WHEN SOMETHING COULD HAVE CHANGED THE ANSWER.
 * `boards.files_checked_through` is the age cutoff of the last look: every ready
 * file created before it was checked against the pages as they then stood. The
 * board is looked at again when the stamp is NULL — never looked at, or cleared
 * by a path that can drop a page's reference to a file (`SaveBoardScene`,
 * `DeleteBoardPage`; nothing else writes an existing page's `scene`, and
 * `background_asset_id` is set only when a page is created) — or when a file
 * created at or after that cutoff has since grown old enough to be judged. A NEW
 * path that drops a reference must clear the stamp too, or a board keeps a dead
 * file until its next save (`BoardFileSweepStampTest`).
 *
 * The stamp is claimed BEFORE the pages are read and set only after the files are
 * judged (see `prune()`), so neither a write during the read nor a killed run can
 * leave a board marked as looked at when it was not.
 *
 * No workspace context is set: every read bypasses the scope by name.
 */
class PruneBoardFilesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RunsAlone;

    public const IDLE_DAYS = 2;

    /**
     * `files_checked_through` while a look is under way: older than any file.
     * Not the epoch: the column is a MySQL TIMESTAMP, whose floor is
     * '1970-01-01 00:00:01' UTC (later still in a session zone ahead of UTC),
     * so '1970-01-01 00:00:00' is refused in strict mode (1292) and stored as
     * zeros without it — SQLite takes either, so only production would say so.
     */
    public const CLAIMED = '2000-01-01 00:00:00';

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
            ->where(fn ($query) => $query->whereNull('files_checked_through')
                ->orWhereExists(fn ($files) => $files->from('media_assets')
                    ->whereColumn('media_assets.owner_id', 'boards.id')
                    ->where('media_assets.owner_type', Board::class)
                    ->where('media_assets.status', MediaAssetStatus::Ready->value)
                    ->whereColumn('media_assets.created_at', '>=', 'boards.files_checked_through')
                    ->where('media_assets.created_at', '<', $idleSince)))
            ->lazyById()
            ->each(fn (Board $board) => $this->prune($board, $idleSince, $delete));
    }

    private function prune(Board $board, Carbon $idleSince, DeleteMediaAsset $delete): void
    {
        // Claimed with an old sentinel, promoted only once the files are judged:
        // a run killed in between (timeout, OOM, a restart) leaves the sentinel,
        // which every file is newer than, so tomorrow looks again; and a save or a
        // page delete during the read sets NULL, which the promotion cannot match.
        DB::update('UPDATE boards SET files_checked_through = ? WHERE id = ?', [self::CLAIMED, $board->id]);

        $this->sweep($board, $idleSince, $delete);

        DB::update(
            'UPDATE boards SET files_checked_through = ? WHERE id = ? AND files_checked_through = ?',
            [$idleSince->format('Y-m-d H:i:s'), $board->id, self::CLAIMED],
        );
    }

    private function sweep(Board $board, Carbon $idleSince, DeleteMediaAsset $delete): void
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
