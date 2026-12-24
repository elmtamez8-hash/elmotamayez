<?php

declare(strict_types=1);

namespace App\Modules\Whiteboard\Actions;

use App\Models\User;
use App\Modules\Media\Enums\MediaAssetStatus;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Whiteboard\Models\Board;
use App\Modules\Whiteboard\Models\BoardPage;
use App\Modules\Whiteboard\Support\BoardAllowance;
use App\Modules\Whiteboard\Support\BoardLock;
use App\Modules\Whiteboard\Support\BoardPageGate;
use App\Modules\Whiteboard\Support\BoardScene;
use App\Modules\Whiteboard\Support\WhiteboardRefusal;
use App\Modules\Whiteboard\Support\WhiteboardSettings;
use App\Shared\Actions\Action;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * File mode: one new page per page of a PDF of THIS board, in order, after the
 * page named — each a frame naming its PDF page (`BoardScene::pdfPage`).
 *
 * ⚠️ THE WHOLE FILE OR NOTHING: the gate reserves every page in ONE statement, the
 * first of the transaction, so a file that does not fit is refused before a page
 * is written (`too_many_pages`), and two imports racing near the ceiling cannot
 * both pass. The byte ceiling counts every new scene together.
 */
final class AddPdfPages extends Action
{
    public function __construct(
        private readonly BoardPageGate $gate,
        private readonly BoardLock $lock,
    ) {}

    /**
     * @param  list<int>  $screens  each PDF page's height in board pages, in order
     * @return list<BoardPage>
     */
    public function handle(Board $board, User $actor, string $tab, ?BoardPage $after, MediaAsset $pdf, string $name, array $screens): array
    {
        // The rule is enforced here too, not only in the request: the Action is the one door.
        // Only a non-HTTP caller reaches these (the request refuses them first), so
        // `bad_pdf` is never shown on the screen. A longer name would write frames
        // that SceneValidator refuses on every later save.
        if ($screens === [] || count($screens) > 300 || mb_strlen($name) > 255) {
            throw new WhiteboardRefusal('bad_pdf');
        }
        foreach ($screens as $count) {
            if ($count < 1 || $count > 20) {
                throw new WhiteboardRefusal('bad_pdf');
            }
        }

        // A ready PDF of THIS board, and nothing else — read off the model, no query,
        // so the gate stays the transaction's first statement.
        if ($pdf->owner_type !== Board::class || (int) $pdf->owner_id !== (int) $board->getKey()
            || $pdf->status !== MediaAssetStatus::Ready || $pdf->mime_type !== 'application/pdf') {
            throw new WhiteboardRefusal('unknown_file');
        }

        $ceiling = WhiteboardSettings::maxPagesPerBoard();

        return DB::transaction(function () use ($board, $actor, $tab, $after, $pdf, $name, $screens, $ceiling): array {
            $this->gate->open($board, count($screens), $ceiling);
            $this->lock->assertHeldBy($board, (int) $actor->getKey(), $tab);

            $scenes = [];
            foreach ($screens as $index => $count) {
                $uuid = (string) Str::orderedUuid();
                $scenes[$uuid] = BoardScene::pdfPage($uuid, $board->background->value, (string) $pdf->uuid, $index + 1, $name, $count);
            }

            // The byte ceiling is the board's, whatever adds the bytes — every page of the file together.
            $total = (int) BoardPage::query()->where('board_id', $board->getKey())->sum('scene_bytes');
            if ($total + array_sum(array_map('strlen', $scenes)) > WhiteboardSettings::maxBoardBytes()) {
                throw new WhiteboardRefusal('board_too_large');
            }
            BoardAllowance::assertRoomForPages((int) $board->workspace_id, array_sum(array_map('strlen', $scenes)));

            $ids = BoardPage::query()->where('board_id', $board->getKey())->orderBy('position')->pluck('id')->all();
            $max = (int) BoardPage::query()->where('board_id', $board->getKey())->max('position');

            $added = [];
            foreach ($scenes as $uuid => $scene) {
                $page = new BoardPage([
                    'workspace_id' => $board->workspace_id,
                    'board_id' => $board->getKey(),
                    'position' => ++$max,
                    'scene' => $scene,
                    'scene_bytes' => strlen($scene),
                ]);
                $page->uuid = (string) $uuid;
                $page->save();
                $added[] = $page;
            }

            $at = $after === null ? count($ids) : (int) array_search($after->getKey(), $ids, true) + 1;
            array_splice($ids, $at, 0, array_map(fn (BoardPage $page): int => (int) $page->getKey(), $added));
            $this->gate->place($board, array_values(array_map('intval', $ids)));

            // Read back in one query: the stored positions and versions, in order.
            return array_values(BoardPage::query()
                ->whereIn('id', array_map(fn (BoardPage $page): int => (int) $page->getKey(), $added))
                ->orderBy('position')
                ->get()
                ->all());
        });
    }
}
