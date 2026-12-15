<?php

declare(strict_types=1);

namespace App\Modules\Schools\Support;

use App\Models\User;
use App\Shared\Contracts\SchoolDirectory;

/**
 * «Which books and links does this person see» — THE ONE SHELF PREDICATE
 * (spec 041 · data-model «الكتب اللي تظهر لكل واحد»).
 *
 * ⚠️ BUILT IN PIECES, AND THIS FILE SAYS WHICH ONES EXIST. US1 ships only
 * {@see available()}, because `/auth/me` carries `books_available` from the
 * first story on. The shelf itself (`forStudent()`, `allows()`) is US2 · T029,
 * the guardian branch US6 · T060 and the teacher branch US7 · T064 — each lands
 * HERE, beside this method, so the sidebar's answer and the page's answer can
 * never be two spellings of one rule.
 */
class BookShelf
{
    public function __construct(private readonly SchoolDirectory $schools) {}

    /**
     * Whether «كتبي» has anything to say to this account (research A4).
     *
     * A student of a country where the school is required: yes — even with no
     * school yet, because the page then asks for one (`needs_school`).
     *
     * ⚠️ THE GUARDIAN (US6) AND THE APPROVED TEACHER (US7) ARE NOT HERE YET, and
     * answer false until their branches land — never a guess at them.
     */
    public function available(User $user): bool
    {
        return $user->studentProfile !== null
            && $this->schools->required($user->country);
    }
}
