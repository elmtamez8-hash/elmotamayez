<?php

declare(strict_types=1);

namespace App\Modules\Schools\Support;

use App\Models\User;
use App\Modules\Identity\Models\StudentProfile;
use App\Modules\Identity\Support\PlatformRole;
use App\Modules\Marketplace\Models\GradeLevel;
use App\Modules\Marketplace\Models\SchoolYearTrack;
use App\Modules\Marketplace\Models\Subject;
use App\Modules\Marketplace\Support\SchoolYearDirectory;
use App\Modules\Schools\Models\School;
use App\Modules\Schools\Models\SchoolBook;
use App\Modules\Schools\Models\SchoolLink;
use App\Modules\Schools\Models\SchoolSuggestion;
use App\Shared\Contracts\GuardianDirectory;
use App\Shared\Contracts\SchoolDirectory;
use App\Shared\Support\GuardianPermission;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * «Which books and links does this person see» — THE ONE SHELF PREDICATE
 * (spec 041 · data-model «الكتب اللي تظهر لكل واحد»).
 *
 * ⛔ THREE READERS, ONE SPELLING. The list (`/books`, {@see forStudent()}), the
 * file door ({@see allows()}, through `SchoolBookPolicy::view`) and the report
 * door ({@see showsLink()}) are each the same two private queries below —
 * {@see linksQuery()} and {@see booksQuery()} — narrowed to one row. A door
 * written beside the list instead of from it is how a screen offers what the
 * door refuses, or the door opens what the screen never showed.
 *
 * ⚠️ NOT A LOCK (SC-003ب). The student picks their own school and year, so
 * this decides what they SEE, not who MAY read: only general, freely-shareable
 * material is uploaded. The real wall is that nobody who is not a student of a
 * required country (or, later, a guardian with the permission or an approved
 * teacher) sees any book at all.
 *
 * ⚠️ BUILT IN PIECES. The guardian branch (US6 · T060) asks each child who
 * granted `books` the STUDENT predicate — never a second one — in
 * {@see available()}, {@see forChild()}, {@see allows()} and {@see showsLink()}.
 * The teacher branch is US7 · T064 (`teacherProfileOf()`) and lands here too,
 * so the sidebar's answer and the page's answer can never be two spellings of
 * one rule. Until then a teacher is answered `not_offered`, and so is a
 * guardian asking `/books` for THEMSELVES (their shelf is `/books/child`).
 */
class BookShelf
{
    public function __construct(
        private readonly SchoolDirectory $schools,
        private readonly SchoolYearDirectory $years,
        private readonly GuardianDirectory $guardians,
    ) {}

    /**
     * Whether «كتبي» has anything to say to this account (research A4).
     *
     * A student of a country where the school is required: yes — even with no
     * school yet, because the page then asks for one (`needs_school`) — exactly
     * `! not_offered`, since {@see resolve()} starts with the same student
     * predicate. Or a guardian with such a child who granted `books` (US6).
     */
    public function available(User $user): bool
    {
        if ($this->offeredToStudent($user)) {
            return true;
        }

        // US6 · A5: a guardian with at least one child who granted `books` and
        // whose own shelf is offered — a guardian of non-Qatari children gets no
        // «كتب أبنائي», exactly as a non-Qatari student gets no «كتبي».
        return $this->booksChildren($user)->contains(fn (User $child): bool => $this->offeredToStudent($child));
    }

    /**
     * One child's shelf, read by their guardian (US6 · T060, `GET /books/child`).
     *
     * ⚠️ ONE 404 FOR EVERY REFUSAL (research A11): no such account, not this
     * guardian's child, a pending or revoked relation, or `books` withheld by
     * the student — the same answer, so the route never confirms which uuids
     * are students. The child is found ONLY among
     * `childrenOf($guardian, GuardianPermission::Books)`, never looked up first
     * and checked after.
     */
    public function forChild(User $guardian, string $studentUuid): Shelf
    {
        $child = $this->booksChildren($guardian)->first(
            fn (User $candidate): bool => (string) $candidate->uuid === $studentUuid,
        );

        if ($child === null) {
            throw new NotFoundHttpException;
        }

        return $this->forStudent($child);
    }

    /**
     * The student's shelf, in a FIXED number of queries whatever the number of
     * items (`StudentShelfTest`): the context (profile, school, the year's
     * tracks), one for the links, one for the books and one for the books'
     * subjects. Year names and the stage come from {@see SchoolYearDirectory}.
     */
    public function forStudent(User $user): Shelf
    {
        $context = $this->resolve($user);

        if ($context === null) {
            return Shelf::notOffered();
        }

        $links = $this->linksQuery($context)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $yearLinks = [];
        $stageLinks = [];
        $generalLinks = [];

        foreach ($links as $link) {
            if ($link->school_id === null) {
                $generalLinks[] = $link;
            } elseif ($link->school_year_id !== null) {
                $yearLinks[] = $link;
            } else {
                $stageLinks[] = $link;
            }
        }

        $books = $context['bookable']
            ? array_values($this->booksQuery($context)->orderBy('sort_order')->orderBy('id')->get()->all())
            : [];

        $subjectIds = array_values(array_unique(array_filter(
            array_map(fn (SchoolBook $book): ?int => $book->subject_id, $books),
        )));

        /** @var array<int, string> $subjectNames */
        $subjectNames = $subjectIds === []
            ? []
            : Subject::query()->whereIn('id', $subjectIds)->get(['id', 'name'])
                ->mapWithKeys(fn (Subject $subject): array => [(int) $subject->id => (string) $subject->name])
                ->all();

        return new Shelf(
            audience: 'student',
            state: $context['state'],
            school: $context['school'],
            schoolYearName: $this->years->nameFor($context['year_slug']),
            yearLinks: $yearLinks,
            stageLinks: $stageLinks,
            books: $books,
            generalLinks: $generalLinks,
            trackNames: $context['track_names'],
            subjectNames: $subjectNames,
        );
    }

    /**
     * Whether this account may open this book — the list's own predicate on one
     * row. `SchoolBookPolicy::view` asks it after the admin branch.
     */
    public function allows(User $user, SchoolBook $book): bool
    {
        if ($this->studentAllows($user, $book)) {
            return true;
        }

        // US6: a guardian opens a book on the shelf of any child who granted
        // `books` — each child asked through the SAME student predicate.
        return $this->booksChildren($user)->contains(fn (User $child): bool => $this->studentAllows($child, $book));
    }

    private function studentAllows(User $user, SchoolBook $book): bool
    {
        $context = $this->resolve($user);

        return $context !== null
            && $context['bookable']
            && $this->booksQuery($context)->whereKey($book->getKey())->exists();
    }

    /** Whether this link is on this account's shelf — the report door (FR-018). */
    public function showsLink(User $user, SchoolLink $link): bool
    {
        if ($this->studentShowsLink($user, $link)) {
            return true;
        }

        // US6: a guardian reports a link on their child's shelf.
        return $this->booksChildren($user)->contains(fn (User $child): bool => $this->studentShowsLink($child, $link));
    }

    private function studentShowsLink(User $user, SchoolLink $link): bool
    {
        $context = $this->resolve($user);

        return $context !== null
            && $this->linksQuery($context)->whereKey($link->getKey())->exists();
    }

    /**
     * Whether this account is a student of a required country — the student
     * branch of {@see available()}, and the first question {@see resolve()}
     * asks. Kept apart because `resolve()` reads the student profile next: a
     * guardian passing {@see available()} has none.
     */
    private function offeredToStudent(User $user): bool
    {
        return $user->studentProfile !== null
            && $this->schools->required($user->country);
    }

    /**
     * The guardian's children who granted `books` (research A5), each with
     * their profile loaded in one query.
     *
     * @return EloquentCollection<int, User>
     */
    private function booksChildren(User $guardian): EloquentCollection
    {
        // Only a parent account is ever a guardian (`LinkGuardian`), so nobody
        // else pays the relation query — `/auth/me` asks this on every load.
        if ($guardian->platform_role !== PlatformRole::Parent) {
            return new EloquentCollection;
        }

        // The contract answers a base Collection; wrapped to eager-load the
        // profiles in one query rather than one per child.
        return (new EloquentCollection(
            $this->guardians->childrenOf($guardian, GuardianPermission::Books)->all(),
        ))->load('studentProfile');
    }

    /**
     * Who this student is, for the shelf: the EFFECTIVE school (data-model
     * «مدرسة الطالب الفعلية»), the year, the stage, the track — and the state.
     *
     * ⚠️ THE EFFECTIVE SCHOOL IS NOT `School::offeredFor()`. That scope asks
     * `is_active`, and a hidden school keeps every student already linked to it
     * (US5-2). What it does ask is that the school serves the stage derived from
     * the student's year — a student who moved up a stage keeps the column and
     * loses the shelf until they name their new school (`needs_school`).
     *
     * @return array{
     *     state: string,
     *     school: School|null,
     *     country: string,
     *     stage_id: int|null,
     *     year_id: int|null,
     *     year_slug: string|null,
     *     track_id: int|null,
     *     track_names: array<int, string>,
     *     bookable: bool,
     * }|null null when the shelf is not offered at all
     */
    private function resolve(User $user): ?array
    {
        if (! $this->offeredToStudent($user)) {
            return null;
        }

        /** @var StudentProfile $profile */
        $profile = $user->studentProfile;
        $country = strtoupper((string) $user->country);
        $yearSlug = $profile->school_year_slug;
        $yearId = $this->years->idFor($yearSlug);
        $stageId = $yearId !== null
            ? $this->years->stageIdFor($yearSlug)
            : $this->stageIdForSlug($profile->stageSlug());

        $context = [
            'state' => Shelf::NEEDS_SCHOOL,
            'school' => null,
            'country' => $country,
            'stage_id' => $stageId,
            'year_id' => $yearId,
            'year_slug' => $yearId === null ? null : $yearSlug,
            'track_id' => null,
            'track_names' => [],
            'bookable' => false,
        ];

        if ($profile->school_id === null) {
            $pending = SchoolSuggestion::query()
                ->where('pending_student_user_id', $user->getKey())
                ->exists();

            return ['state' => $pending ? Shelf::SUGGESTION_PENDING : Shelf::NEEDS_SCHOOL] + $context;
        }

        $school = $stageId === null ? null : School::query()
            ->whereKey($profile->school_id)
            ->whereExists(fn ($stage) => $stage
                ->select(DB::raw(1))
                ->from('school_stage')
                ->whereColumn('school_stage.school_id', 'schools.id')
                ->where('school_stage.grade_level_id', $stageId))
            ->first(['id', 'uuid', 'name']);

        if ($school === null) {
            return $context;
        }

        $context['school'] = $school;

        // A legacy student with a stage and no year: the stage's links, and the
        // page asks for the year. No books — every book belongs to a year.
        if ($yearId === null) {
            return ['state' => Shelf::NEEDS_YEAR] + $context;
        }

        $tracks = SchoolYearTrack::query()
            ->where('school_year_id', $yearId)
            ->get(['id', 'name', 'is_active']);

        // A stored track of ANOTHER year (the year changed under it) is no track.
        $trackId = $tracks->contains('id', $profile->school_year_track_id)
            ? $profile->school_year_track_id
            : null;

        $context['track_id'] = $trackId;
        $context['track_names'] = $tracks
            ->mapWithKeys(fn (SchoolYearTrack $track): array => [(int) $track->id => (string) $track->name])
            ->all();
        $context['bookable'] = true;

        // FR-023ب: no track yet on a year that has them — the trackless items
        // still show, and the page asks for the track.
        $context['state'] = $trackId === null && $tracks->contains('is_active', true)
            ? Shelf::NEEDS_TRACK
            : Shelf::READY;

        return $context;
    }

    /**
     * The links of the student's school and stage, then the general links of
     * their country — the data-model predicate, written once.
     *
     * ⚠️ THE TRACK CONDITION IS GROUPED INSIDE `where(fn …)`. An `orWhere`
     * outside a group would bind looser than the AND before it and hand a
     * science student the literary link of every school. And with no track the
     * condition is `whereNull` — `= NULL` is never true.
     *
     * @param  array{school: School|null, country: string, stage_id: int|null, year_id: int|null, track_id: int|null}  $context
     * @return Builder<SchoolLink>
     */
    private function linksQuery(array $context): Builder
    {
        $school = $context['school'];

        return SchoolLink::query()->where(function (Builder $shelf) use ($context, $school): void {
            $shelf->where(fn (Builder $general) => $general
                ->whereNull('school_id')
                ->where('country', $context['country']));

            if ($school === null) {
                return;
            }

            $shelf->orWhere(fn (Builder $own) => $own
                ->where('school_id', $school->getKey())
                ->where('grade_level_id', $context['stage_id'])
                ->where(function (Builder $scope) use ($context): void {
                    $scope->whereNull('school_year_id');

                    if ($context['year_id'] === null) {
                        return;
                    }

                    $scope->orWhere(fn (Builder $year) => $year
                        ->where('school_year_id', $context['year_id'])
                        ->where(fn (Builder $track) => $this->trackCondition($track, $context['track_id'])));
                }));
        });
    }

    /**
     * The active books of the student's school, year and track.
     *
     * @param  array{school: School|null, year_id: int|null, track_id: int|null}  $context
     * @return Builder<SchoolBook>
     */
    private function booksQuery(array $context): Builder
    {
        return SchoolBook::query()
            ->where('school_id', $context['school']?->getKey())
            ->where('school_year_id', $context['year_id'])
            ->where('is_active', true)
            ->where(fn (Builder $track) => $this->trackCondition($track, $context['track_id']));
    }

    /**
     * «No track, or mine» — with no track of my own, only the trackless.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     */
    private function trackCondition(Builder $query, ?int $trackId): void
    {
        $query->whereNull('school_year_track_id');

        if ($trackId !== null) {
            $query->orWhere('school_year_track_id', $trackId);
        }
    }

    /**
     * A stage slug's id for a student with no year — read off the year map
     * (every stage that has a year is in it), so it usually costs no query.
     */
    private function stageIdForSlug(?string $stageSlug): ?int
    {
        if ($stageSlug === null) {
            return null;
        }

        foreach ($this->years->all() as $year) {
            if ($year['stage'] === $stageSlug) {
                return $year['grade_level_id'];
            }
        }

        $id = GradeLevel::query()->where('slug', $stageSlug)->value('id');

        return $id === null ? null : (int) $id;
    }
}
