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

/**
 * Delete a book and its file (spec 041 · FR-015أ · SC-007).
 *
 * ⚠️ THE SAME CONDITIONAL CLAIM AS A REPLACEMENT: the row goes only
 * `WHERE file_path = $path`. A delete opened before somebody replaced the file
 * would otherwise remove the row and then the OLD path — leaving the new file
 * with no row for ever (or until the prune). The file goes after commit.
 *
 * The only delete of a book: the relation manager has no bulk delete, because a
 * bulk delete is a query that writes no file.
 */
class DeleteSchoolBook extends Action
{
    public function handle(User $actor, SchoolBook $book): void
    {
        Gate::forUser($actor)->authorize('delete', $book);

        $path = $book->file_path;

        $deleted = DB::transaction(function () use ($book, $path): int {
            $count = SchoolBook::query()
                ->whereKey($book->getKey())
                ->where('file_path', $path)
                ->delete();

            if ($count === 1) {
                DB::afterCommit(fn () => SchoolBookFiles::discard($path));
            }

            return (int) $count;
        });

        if ($deleted !== 1) {
            throw new DomainException('الكتاب تغيّر منذ فتحت الشاشة، أعد المحاولة.');
        }
    }
}
