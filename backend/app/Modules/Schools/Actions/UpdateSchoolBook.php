<?php

declare(strict_types=1);

namespace App\Modules\Schools\Actions;

use App\Models\User;
use App\Modules\Schools\Models\SchoolBook;
use App\Shared\Actions\Action;
use Illuminate\Support\Facades\Gate;

/**
 * The book's edit form: its fields, and — when a new PDF was attached — its file
 * (spec 041 · FR-015, FR-015أ).
 *
 * Everything is checked before anything is written: the fields by
 * `StoreSchoolBook::details()`, the file by `ReplaceSchoolBookFile`, which runs
 * first so a refused or lost replacement leaves the fields untouched too. An
 * empty upload field is «keep the file».
 */
class UpdateSchoolBook extends Action
{
    public function __construct(private readonly ReplaceSchoolBookFile $replace) {}

    /** @param  array<string, mixed>  $data */
    public function handle(User $actor, SchoolBook $book, array $data, mixed $pdf = null): SchoolBook
    {
        Gate::forUser($actor)->authorize('update', $book);

        $details = StoreSchoolBook::details($book->school, $data);

        if ($pdf !== null && $pdf !== '' && $pdf !== []) {
            $book = $this->replace->handle($actor, $book, $pdf);
        }

        $book->fill($details)->save();

        return $book;
    }
}
