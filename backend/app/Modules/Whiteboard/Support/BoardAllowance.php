<?php

declare(strict_types=1);

namespace App\Modules\Whiteboard\Support;

use App\Modules\Media\Support\StorageAllowance;
use App\Modules\Whiteboard\Models\Board;
use App\Modules\Whiteboard\Models\BoardPage;

/**
 * What one workspace may hold in boards. Every other ceiling is per board, so
 * without this one a new board starts them all again.
 *
 * ponytail: read then write, so parallel requests may pass it by a few boards;
 * lock the workspace row if that ever matters.
 */
final class BoardAllowance
{
    public static function assertRoomForBoard(int $workspaceId): void
    {
        $held = Board::query()->withoutWorkspaceScope()->where('workspace_id', $workspaceId)->count();

        if ($held >= StorageAllowance::shareOf($workspaceId, WhiteboardSettings::maxBoardsPerWorkspace())) {
            throw new WhiteboardRefusal('boards_full');
        }
    }

    public static function assertRoomForPages(int $workspaceId, int $bytes): void
    {
        $held = (int) BoardPage::query()->withoutWorkspaceScope()->where('workspace_id', $workspaceId)->sum('scene_bytes');

        if ($held + $bytes > StorageAllowance::shareOf($workspaceId, WhiteboardSettings::maxWorkspaceBoardBytes())) {
            throw new WhiteboardRefusal('boards_full');
        }
    }

    public static function assertRoomForFiles(int $workspaceId, int $bytes): void
    {
        if (! StorageAllowance::hasRoomFor($workspaceId, $bytes)) {
            throw new WhiteboardRefusal('workspace_files_full');
        }
    }
}
