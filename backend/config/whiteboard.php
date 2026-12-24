<?php

declare(strict_types=1);

/*
| Spec 039 — the teacher's whiteboard.
|
| Defaults only: every number here is a `platform_settings` row the operator edits
| from the panel («السبّورة» in ManagePlatformSettings), read through
| `WhiteboardSettings`. The import keys arrive with story 4.
*/
return [
    // One page's scene document. A scene with no images is a few KB; freehand
    // strokes carry their pressures, so a dense page reaches hundreds of KB.
    'max_scene_bytes' => 2 * 1024 * 1024,

    // Every page of one board together — `GET /boards/{board}` returns them all.
    'max_board_bytes' => 50 * 1024 * 1024,

    'max_pages_per_board' => 300,

    // Every file uploaded to one board together (pictures and PDFs), owner
    // decision 2026-12-09. A file no page names any more is swept nightly
    // (`PruneBoardFilesJob`), so this counts what the board really holds.
    'max_board_file_bytes' => 100 * 1024 * 1024,

    // One workspace's boards together; a tenth of each until a teacher in it is approved.
    'max_boards_per_workspace' => 1000,
    'max_workspace_board_bytes' => 2 * 1024 * 1024 * 1024,
];
