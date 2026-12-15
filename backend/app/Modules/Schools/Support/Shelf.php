<?php

declare(strict_types=1);

namespace App\Modules\Schools\Support;

use App\Modules\Schools\Models\School;
use App\Modules\Schools\Models\SchoolBook;
use App\Modules\Schools\Models\SchoolLink;

/**
 * One reader's «كتبي», as {@see BookShelf} decided it (spec 041 · T029).
 *
 * A value, never a query: every name it needs is already in the maps, so the
 * Resource that renders it runs no query per row (`database.md` — a Resource
 * runs once per row).
 */
final readonly class Shelf
{
    public const READY = 'ready';

    public const NEEDS_SCHOOL = 'needs_school';

    public const NEEDS_YEAR = 'needs_year';

    public const NEEDS_TRACK = 'needs_track';

    public const SUGGESTION_PENDING = 'suggestion_pending';

    public const NOT_OFFERED = 'not_offered';

    /**
     * @param  list<SchoolLink>  $yearLinks
     * @param  list<SchoolLink>  $stageLinks
     * @param  list<SchoolBook>  $books
     * @param  list<SchoolLink>  $generalLinks
     * @param  array<int, string>  $trackNames  track id ⇒ name — the student's year's, or the teacher's items'
     * @param  array<int, string>  $subjectNames  subject id ⇒ name, the books' subjects only
     * @param  list<array{school: School, yearLinks: list<SchoolLink>, stageLinks: list<SchoolLink>, books: list<SchoolBook>}>  $groups  a TEACHER's schools (US7), each with its own items; a student's shelf uses `$school` and the flat lists instead
     * @param  array<int, string>  $yearNames  year id ⇒ name, for a teacher's items, which span several years
     */
    public function __construct(
        public string $audience,
        public string $state,
        public ?School $school = null,
        public ?string $schoolYearName = null,
        public array $yearLinks = [],
        public array $stageLinks = [],
        public array $books = [],
        public array $generalLinks = [],
        public array $trackNames = [],
        public array $subjectNames = [],
        public array $groups = [],
        public array $yearNames = [],
    ) {}

    public static function notOffered(string $audience = 'student'): self
    {
        return new self($audience, self::NOT_OFFERED);
    }
}
