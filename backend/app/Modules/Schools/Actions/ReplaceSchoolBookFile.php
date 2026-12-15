<?php

declare(strict_types=1);

namespace App\Modules\Schools\Actions;

use App\Models\User;
use App\Modules\Schools\Models\SchoolBook;
use App\Modules\Schools\Support\SchoolBookFiles;
use App\Shared\Actions\Action;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * Put a new PDF under an existing book (spec 041 · FR-015أ · SC-007 · research A2).
 *
 * ⚠️ THE SWAP IS A CONDITIONAL UPDATE, NEVER A READ FOLLOWED BY A WRITE. The
 * path read from `$book` is the one the admin's screen was opened on; the row is
 * moved only `WHERE file_path = $old`. Two admins replacing the same book at once
 * both write a fresh file, and exactly one UPDATE matches: the other sees a zero
 * count, deletes its own new file and is told to try again — one winner, no
 * orphan (the `RecordBoardExport` pattern).
 *
 * ⚠️ THE OLD FILE GOES AFTER COMMIT, AND ONLY WHEN THE ROW MOVED. Deleted before,
 * a rolled-back transaction leaves the row naming a file that is gone. And any
 * exception between the write and the commit deletes the NEW file, so a failed
 * replacement leaves the book exactly as it was.
 */
class ReplaceSchoolBookFile extends Action
{
    public function handle(User $actor, SchoolBook $book, mixed $pdf): SchoolBook
    {
        Gate::forUser($actor)->authorize('update', $book);

        $file = SchoolBookFiles::accept($pdf);
        $old = $book->file_path;
        ['path' => $new, 'size' => $size] = SchoolBookFiles::write($file);

        try {
            $swapped = DB::transaction(function () use ($book, $old, $new, $size): int {
                $count = SchoolBook::query()
                    ->whereKey($book->getKey())
                    ->where('file_path', $old)
                    ->update(['file_path' => $new, 'size_bytes' => $size, 'updated_at' => now()]);

                if ($count === 1) {
                    DB::afterCommit(fn () => SchoolBookFiles::discard($old));
                }

                return $count;
            });
        } catch (Throwable $e) {
            SchoolBookFiles::discard($new);

            throw $e;
        }

        if ($swapped !== 1) {
            // Replaced or deleted by somebody else since this screen was opened.
            SchoolBookFiles::discard($new);

            throw new DomainException('الكتاب تغيّر منذ فتحت الشاشة، أعد المحاولة.');
        }

        SchoolBookFiles::forget($file);

        return $book->refresh();
    }
}
