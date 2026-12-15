<?php

declare(strict_types=1);

namespace App\Modules\Schools\Policies;

use App\Models\User;
use App\Modules\Schools\Models\SchoolBook;
use App\Modules\Schools\Support\BookShelf;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;

/**
 * Who may open or write a PDF book (spec 041 · A3).
 *
 * Writing is `schools.manage` alone. Reading (`view`) is the admin — a hidden
 * book included — then {@see BookShelf::allows()}: the ONE shelf predicate the
 * list is built from, so the file door cannot disagree with the screen. The
 * student branch is US2 (T029), the guardian's (US6 · T060) is inside
 * `BookShelf::allows()` — any child who granted `books` whose shelf holds the
 * book — and the teacher (US7 · T064) arrives there too, never here.
 *
 * ⚠️ A DENIAL HERE IS ANSWERED 404 BY THE FILE DOOR, NEVER 403 (research A11):
 * «not yours» and «does not exist» must read the same, or the door confirms
 * which uuids are books.
 */
class SchoolBookPolicy extends SchoolsCataloguePolicy
{
    public function view(User $user, Model $record): Response
    {
        if ($this->manage($user)->allowed()) {
            return Response::allow();
        }

        return $record instanceof SchoolBook && app(BookShelf::class)->allows($user, $record)
            ? Response::allow()
            : Response::deny();
    }
}
