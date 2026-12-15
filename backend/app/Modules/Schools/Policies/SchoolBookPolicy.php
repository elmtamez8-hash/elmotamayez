<?php

declare(strict_types=1);

namespace App\Modules\Schools\Policies;

use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;

/**
 * Who may open or write a PDF book (spec 041 · A3).
 *
 * Writing is `schools.manage` alone. Reading (`view`) is the admin today; the
 * student, guardian and teacher branches arrive with US2 (T029), US6 (T060)
 * and US7 (T064), and each one will ask `BookShelf::allows()` — the ONE shelf
 * predicate the list is built from, so the file door cannot disagree with the
 * screen.
 */
class SchoolBookPolicy extends SchoolsCataloguePolicy
{
    public function view(User $user, Model $record): Response
    {
        return $this->manage($user);
    }
}
