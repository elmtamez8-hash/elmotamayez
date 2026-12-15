<?php

declare(strict_types=1);

namespace App\Modules\Schools\Enums;

/**
 * Which of a link's two stored urls a reader is sent to (spec 041 · FR-014أ).
 *
 * ⚠️ `original` IS THE DEFAULT, AND THE REASON IS THE SHORTENER. Whoever runs a
 * short link can point it somewhere new; the resolved url stays on the old
 * folder for ever. So the student opens what the owner sent, and the resolved
 * url is the backup an admin may switch to — `resolved` only when there IS one.
 *
 * A string column with this backed enum, never `->enum()` (research A8): adding
 * a case to a MySQL ENUM is an ALTER, and to this it is a line.
 */
enum LinkShows: string
{
    case Original = 'original';
    case Resolved = 'resolved';
}
