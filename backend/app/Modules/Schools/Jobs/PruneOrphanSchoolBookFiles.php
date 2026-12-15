<?php

declare(strict_types=1);

namespace App\Modules\Schools\Jobs;

use App\Modules\Schools\Models\SchoolBook;
use App\Modules\Schools\Support\SchoolBookFiles;
use App\Shared\Traits\RunsAlone;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;

/**
 * Nightly: a book file no row names, and abandoned panel uploads (spec 041 ·
 * SC-007 · research A2).
 *
 * The Actions keep files == rows on every path they control; this closes the
 * paths they cannot — a worker killed between the write and the commit, a
 * `delete()` the disk refused (logged, never retried inline).
 *
 * ⚠️ THE FILES ARE LISTED FIRST, THE ROWS READ SECOND. A book stored while this
 * runs is either not in the list (written after it) or in the rows (committed
 * before the read) — never «listed, and its row not yet seen». Read the other way
 * round and a book uploaded in between would be deleted under its own row.
 * And the hour of grace covers the one window left: a file written whose row is
 * still inside its transaction.
 *
 * ⚠️ EVERY ROW, INACTIVE ONES INCLUDED. A hidden book is still a book whose file
 * comes back the moment it is shown again.
 *
 * `livewire-tmp/` on the same disk (`config/livewire.php`): an upload a form never
 * submitted stays there, and it may be a 50 MB PDF — a day is long past any form.
 */
class PruneOrphanSchoolBookFiles implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RunsAlone;

    public const ORPHAN_GRACE_SECONDS = 3600;

    public const UPLOAD_GRACE_SECONDS = 86400;

    public function __construct()
    {
        $this->onQueue('maintenance');
    }

    /** @return array{orphans: int, uploads: int} */
    public function handle(): array
    {
        $disk = SchoolBookFiles::disk();

        // 1. The files…
        $files = $disk->files(SchoolBookFiles::DIRECTORY);

        // 2. …then every row.
        $named = SchoolBook::query()->pluck('file_path')->flip();

        $orphanCutoff = now()->getTimestamp() - self::ORPHAN_GRACE_SECONDS;
        $orphans = 0;
        foreach ($files as $file) {
            if (! $named->has($file) && $disk->lastModified($file) < $orphanCutoff) {
                SchoolBookFiles::discard($file);
                $orphans++;
            }
        }

        $uploadCutoff = now()->getTimestamp() - self::UPLOAD_GRACE_SECONDS;
        $uploads = 0;
        foreach ($disk->files(FileUploadConfiguration::directory()) as $file) {
            if ($disk->lastModified($file) < $uploadCutoff) {
                SchoolBookFiles::discard($file);
                $uploads++;
            }
        }

        return ['orphans' => $orphans, 'uploads' => $uploads];
    }
}
