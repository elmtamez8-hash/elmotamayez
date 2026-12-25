<?php

declare(strict_types=1);

namespace App\Modules\Marketplace\Actions\Public;

use App\Modules\Courses\Models\Course;
use App\Modules\Marketplace\DTOs\CourseFilterDTO;
use App\Modules\Marketplace\Models\TeacherProfile;
use App\Shared\Actions\Action;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Anonymous, cross-workspace course listing.
 *
 * publiclyListed() is mandatory, not a refinement — see the trait's docblock.
 * WorkspaceScope adds no condition for a guest, so a query without it returns
 * every workspace's drafts and private courses.
 */
class ListPublicCourses extends Action
{
    /** @return LengthAwarePaginator<int, Course> */
    public function handle(CourseFilterDTO $filters): LengthAwarePaginator
    {
        $query = Course::query()
            ->publiclyListed()
            // Spec 040 — the card's «حصة تجريبية» badge, in the same SELECT.
            ->withTrialFlag()
            ->with([
                'subject',
            ])
            ->withCount([
                // Scoped, and it was not. `withCount('lessons')` counts every row
                // — so a teacher's half-written drafts and their retired archive
                // both inflated the number a visitor is shown, and the course
                // advertised more items than it opens. `FR-062` bans a draft
                // item's fields from a public payload, and a count computed from
                // those items is the same leak arriving as one number.
                'lessons as lessons_count' => fn ($query) => $query->visibleToStudents(),
                'enrollments as enrolled_count',
            ]);

        $this->applyFilters($query, $filters);
        $this->applySort($query, $filters->sort);

        $page = $query->paginate(perPage: $filters->perPage, page: $filters->page);

        // One answer for the page, not a query per card.
        Course::primeTeachers($page->items());

        return $page;
    }

    /** @param Builder<Course> $query */
    private function applyFilters(Builder $query, CourseFilterDTO $filters): void
    {
        // The course's OWN subject — the one its card shows. It read the author's
        // subjects, written when a course had none (every course has carried one
        // since 2026-08-27), so a computer-science teacher's «عامّ» course was
        // listed under computer science (reported 2026-10-27).
        $query->when($filters->subject, fn (Builder $q, string $slug) => $q->whereHas(
            'subject',
            fn (Builder $sub) => $sub->where('subjects.slug', $slug),
        ));

        // The course's own stage when the teacher chose one, so a secondary course
        // is not listed under the preparatory stage its author also teaches. Only
        // a course with NO stage (`courses.grade_level` is optional, and most
        // carry none) falls back to its author's stages, so none drops out.
        $query->when($filters->gradeLevel, fn (Builder $q, string $slug) => $q->where(fn (Builder $stage) => $stage
            ->where('courses.grade_level', $slug)
            ->orWhere(fn (Builder $unset) => self::throughTeacher(
                $unset->whereNull('courses.grade_level'),
                '.gradeLevels',
                fn (Builder $sub) => $sub->where('grade_levels.slug', $slug),
            ))));

        $query->when($filters->teacher, fn (Builder $q, string $uuid) => self::throughTeacher(
            $q,
            '',
            fn (Builder $sub) => $sub->where('teacher_profiles.uuid', $uuid),
        ));

        $query->when(
            in_array($filters->type, Course::types(), true) ? $filters->type : null,
            fn (Builder $q, string $type) => $q->where('course_type', $type),
        );

        // No price filter and no price sort (T002 · T089أ): the course price left
        // the browsing surface and stayed on the buyable unit's own page. A range
        // filter is a browsing surface too, and the noisiest one.
    }

    /**
     * Through the course's TEACHER — `Course::teacherProfileForListing()` in
     * SQL. The profiles are read without the workspace scope, so a signed-in
     * reader's own workspace never narrows the marketplace.
     *
     * @param  Builder<Course>  $query
     * @return Builder<Course>
     */
    private static function throughTeacher(Builder $query, string $path, Closure $constraint): Builder
    {
        $profiles = TeacherProfile::query()->withoutWorkspaceScope()->select('user_id');
        $path === '' ? $constraint($profiles) : $profiles->whereHas(ltrim($path, '.'), $constraint);

        return $query->where(fn (Builder $teacher) => $teacher
            ->whereIn('courses.teacher_user_id', $profiles)
            ->orWhere(fn (Builder $unplaced) => $unplaced
                ->whereNull('courses.teacher_user_id')
                ->whereHas('workspace', fn (Builder $workspace) => $workspace->whereIn('owner_user_id', $profiles))));
    }

    /** @param Builder<Course> $query */
    private function applySort(Builder $query, string $sort): void
    {
        match ($sort) {
            CourseFilterDTO::SORT_NEWEST => $query->orderByDesc('created_at'),
            default => $query->orderByDesc('enrolled_count'),
        };

        $query->orderBy('id');
    }
}
