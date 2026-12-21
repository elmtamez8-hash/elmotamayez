<?php

declare(strict_types=1);

namespace App\Shared\Support;

use Illuminate\Auth\Access\Response;
use Illuminate\Validation\ValidationException;

/**
 * Spec 043, R4 — the TWO shapes of a staff-scope refusal, and nothing else.
 *
 *  - A ROW outside the reader's scope does not exist for them: 404
 *    ({@see rowRefusal()}). A 403 «خارج نطاق عملك» on a colleague's uuid told
 *    the reader the row was there.
 *  - A WRITE that must name a course of the actor's own (a create or save
 *    with none, or with a far one) is a form error: 422 ({@see pickYourCourse()}),
 *    so the screen can point at the field.
 */
final class StaffScope
{
    public static function rowRefusal(): Response
    {
        return Response::denyAsNotFound();
    }

    /** @throws ValidationException */
    public static function pickYourCourse(string $field = 'course'): never
    {
        throw ValidationException::withMessages([$field => 'اختر كورساً من كورساتك.']);
    }

    /**
     * A placement check (`placeInCourse`) asked about a course named in the
     * BODY: a scope refusal there is a field to correct (422), any other
     * refusal stands as it is.
     */
    public static function authorizePlacement(Response $decision, string $field = 'course'): void
    {
        if ($decision->status() === 404) {
            self::pickYourCourse($field);
        }

        $decision->authorize();
    }

    /**
     * A staff list narrowed to the reader's courses — plus the course-less rows
     * when the reader does course-less work (`mayActOnCourse(…, null)`: the
     * owner's own unconfined assistant, owner decision 2026-12-21).
     *
     * @template TBuilder of \Illuminate\Contracts\Database\Query\Builder
     *
     * @param  TBuilder  $query
     * @param  list<int>  $courseIds
     * @return TBuilder
     */
    public static function whereCourseIn($query, string $column, array $courseIds, bool $withCourseless)
    {
        $query->where(fn ($own) => $own
            ->whereIn($column, $courseIds)
            ->when($withCourseless, fn ($none) => $none->orWhereNull($column)));

        return $query;
    }

    /**
     * Spec 043 — a row a form REFERENCES (a lesson, a session, a bank question)
     * that the reader cannot reach answers 404, the same as the row's own door.
     */
    public static function abortUnlessReachable(bool $reachable): void
    {
        abort_unless($reachable, 404);
    }
}
