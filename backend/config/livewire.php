<?php

declare(strict_types=1);

/*
| Livewire — only the temporary upload block (spec 041 · research A2).
|
| ⚠️ EVERY KEY OF `temporary_file_upload` IS RESTATED, NOT ONLY THE THREE THAT
| CHANGED. Livewire merges this file over its own with `mergeConfigFrom()`, which
| is SHALLOW: a top-level key here replaces the package's whole sub-array, so
| leaving `directory`, `middleware`, `preview_mimes` or `cleanup` out would drop
| them. Every other top-level key still comes from
| `vendor/livewire/livewire/config/livewire.php` (v4.4).
|
| ⚠️ THIS IS A LIMIT ON EVERY UPLOAD IN `/admin`, not on books alone. Each field
| keeps its own `maxSize()`; this is only the ceiling the temporary upload may
| reach before any field rule runs. The PHP ini beside it
| (`docker/backend.Dockerfile`: 55M / 56M) has to stay above it.
*/
return [
    'temporary_file_upload' => [
        // ⚠️ `local` (the private disk), NEVER the default: `FILESYSTEM_DISK`
        // is `public` here, and a temporary upload there sits under `/storage`
        // where anyone with its name can fetch it — including a PDF book before
        // the Action has checked it.
        'disk' => 'local',
        // 50 MB — the PDF book ceiling (`StoreSchoolBook`), a fixed number.
        'rules' => 'file|max:51200',
        'directory' => null,
        'middleware' => null,
        'preview_mimes' => [
            'png', 'gif', 'bmp', 'svg', 'wav', 'mp4',
            'mov', 'avi', 'wmv', 'mp3', 'm4a',
            'jpg', 'jpeg', 'mpga', 'webp', 'wma',
        ],
        // Minutes. 50 MB over a slow connection takes longer than the default 5.
        'max_upload_time' => 20,
        'cleanup' => true,
    ],
];
