<?php

declare(strict_types=1);

namespace App\Modules\Whiteboard\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Whiteboard\Actions\CreateBoard;
use App\Modules\Whiteboard\Actions\DeleteBoard;
use App\Modules\Whiteboard\Actions\DuplicateBoard;
use App\Modules\Whiteboard\Actions\ListBoards;
use App\Modules\Whiteboard\Actions\UpdateBoard;
use App\Modules\Whiteboard\Data\BoardData;
use App\Modules\Whiteboard\Http\Requests\ListBoardsRequest;
use App\Modules\Whiteboard\Http\Requests\StoreBoardRequest;
use App\Modules\Whiteboard\Http\Requests\UpdateBoardRequest;
use App\Modules\Whiteboard\Http\Resources\BoardDetailResource;
use App\Modules\Whiteboard\Http\Resources\BoardResource;
use App\Modules\Whiteboard\Models\Board;
use App\Modules\Whiteboard\Models\BoardPage;
use App\Modules\Whiteboard\Support\BoardOwnership;
use App\Shared\Support\WorkspaceContext;
use DomainException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Cache;

/**
 * Boards: list, create, open, rename/move (spec 039 · US1). Validation → DTO →
 * Action → Resource; the rules live in the Actions.
 */
class BoardController extends Controller
{
    public function index(ListBoardsRequest $request, ListBoards $list): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Board::class);

        return BoardResource::collection(
            $list->handle($this->currentUser($request), $this->workspaceId(), $request->filters()),
        );
    }

    public function store(StoreBoardRequest $request, CreateBoard $create): JsonResponse
    {
        $this->authorize('create', Board::class);

        $board = $create->handle(BoardData::fromArray($request->validated()), $this->workspaceId(), $this->currentUser($request));

        return (new BoardResource($this->loaded($board)))->response()->setStatusCode(201);
    }

    /** The first pages a board opens on carry their scene with `?scenes=first`; the rest come after. */
    public const FIRST_SCENES = 3;

    /** The most pages `?except=` names (the browser sends no more): a bounded URL. */
    public const HELD_SCENES_MAX = 50;

    private const PAGE_COLUMNS = [
        'id', 'uuid', 'workspace_id', 'board_id', 'position', 'scene', 'scene_bytes', 'version',
        'client_tab', 'client_rev', 'background_asset_id', 'created_at', 'updated_at',
    ];

    /**
     * A whole board can be 50 MB of pages in memory, so one person opens one at a
     * time. The opening screen (`scenes=first`) is small and never waits.
     */
    public function show(Request $request, Board $board): JsonResponse
    {
        $this->authorize('view', $board);

        $detail = fn (): JsonResponse => $this->detail($request, $board)->response();

        if ($request->query('scenes') === 'first') {
            return $detail();
        }

        try {
            return Cache::lock('board-open:'.$this->currentUser($request)->getKey(), 60)->block(5, $detail);
        } catch (LockTimeoutException) {
            abort(429, 'سبّورة أخرى تُفتح الآن. انتظر لحظة ثم أعد المحاولة.');
        }
    }

    private function detail(Request $request, Board $board): BoardDetailResource
    {

        /*
         * `?scenes=first`: the board opens on its first screen, and the browser
         * asks for the whole board behind it. Every page keeps its version; the
         * pages past the first come WITHOUT their scene (not read at all — up to
         * 2 MB each), and the browser tracks a page's version only together with
         * its scene, so a save never pairs one response's scene with another's
         * version.
         *
         * `?except=uuid,uuid`: the whole board behind the opening, without the
         * scenes the browser already holds — named by uuid, never by position, so
         * a page inserted meanwhile is still sent. Those pages stay LISTED (with
         * their version, scene null): the browser tells a deleted page by its
         * absence, and writes a scene only into a page still waiting.
         */
        $first = $request->query('scenes') === 'first';
        $held = $first ? [] : $this->heldScenes($request);
        $partial = $first || $held !== [];
        $board = $this->loaded($board)->load([
            'pages' => fn ($pages) => $partial ? $pages->select(array_diff(self::PAGE_COLUMNS, ['scene'])) : $pages,
            'pages.backgroundAsset:id,uuid',
            'lessonExports.lesson:id,uuid,title',
            'lessonExports.mediaAsset',
        ]);

        if ($partial) {
            $sent = $first
                ? $board->pages->take(self::FIRST_SCENES)
                : $board->pages->reject(fn (BoardPage $page) => in_array($page->uuid, $held, true));
            $scenes = BoardPage::query()->whereIn('id', $sent->modelKeys())->pluck('scene', 'id');
            $sent->each(fn (BoardPage $page) => $page->setAttribute('scene', $scenes[$page->getKey()] ?? null));
        }

        return new BoardDetailResource($board);
    }

    public function update(UpdateBoardRequest $request, Board $board, UpdateBoard $update): BoardResource
    {
        $this->authorize('update', $board);

        return new BoardResource($this->loaded(
            $update->handle($board, BoardData::fromArray($request->validated()), $this->currentUser($request)),
        ));
    }

    /** «نسخ»: 202 — the copy appears in the list when its job has filled it. */
    public function duplicate(Request $request, Board $board, DuplicateBoard $duplicate): JsonResponse
    {
        $this->authorize('view', $board);
        $this->authorize('create', Board::class);

        $copy = $duplicate->handle($board, $this->currentUser($request));

        return response()->json(['status' => 'copying', 'uuid' => $copy->uuid], 202);
    }

    public function destroy(Board $board, DeleteBoard $delete): JsonResponse
    {
        $this->authorize('delete', $board);

        $delete->handle($board);

        return response()->json(['status' => 'deleting'], 202);
    }

    /** @return list<string> the page uuids of `?except=`, at most HELD_SCENES_MAX. */
    private function heldScenes(Request $request): array
    {
        $except = $request->query('except');

        if (! is_string($except) || $except === '') {
            return [];
        }

        return array_slice(array_values(array_filter(explode(',', $except), fn (string $uuid) => $uuid !== '')), 0, self::HELD_SCENES_MAX);
    }

    private function loaded(Board $board): Board
    {
        $board->load(['owner:id,uuid,first_name,last_name', 'editor:id,uuid,first_name,last_name', 'lesson:id,uuid,title', 'classSession:id,uuid,starts_at']);
        BoardOwnership::primeFor(new Collection([$board]));

        return $board;
    }

    private function workspaceId(): int
    {
        $id = app(WorkspaceContext::class)->id();

        if ($id === null) {
            // The policy already refused a null context; reaching here means a route
            // without it, and a board written with no workspace belongs to nobody.
            throw new DomainException('تعذّر تحديد مكان العمل.');
        }

        return $id;
    }
}
