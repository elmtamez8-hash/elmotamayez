<?php

declare(strict_types=1);

namespace App\Shared\Contracts;

use DateTimeInterface;

/**
 * What the subscription layer answers to the rest of the product (spec 027).
 *
 * Implemented by `Payments\Support\SubscriptionEligibility`; asked by LiveSessions
 * (the automatic seat claim) and by Learning (the self-enrolment door). Neither
 * module may import a Payments class, and neither may name the `subscriptions` or
 * `plans` tables — this interface is the whole of the crossing.
 *
 * ⚠️ THE FIRST METHOD'S SIGNATURE IS THE THIRD ONE DRAWN, AND EACH PARAMETER IS
 * A DEFECT THAT WAS MEASURED RATHER THAN IMAGINED:
 *
 *  1. IT IS NOT CALLED `coversCourse`. The implementer already declares
 *     `coversCourse(int $studentUserId, int $courseId, ?DateTimeInterface): bool`
 *     with a live caller in `EloquentAccountStanding`. An interface method of the
 *     same name and a different signature is a fatal error at `implements`, and
 *     renaming the existing one breaks its caller.
 *
 *  2. THE MOMENT IS A PARAMETER, NOT `now()`. Every subscription read in this
 *     tree is moment-bound, and `coveringSession()` says why: «a subscription
 *     that ran out overnight still paid for yesterday's lesson». Without it, a
 *     teacher scheduling in September for October books a student whose window
 *     closes in between — and the charge path, which DOES ask the moment, then
 *     debits a credit for the seat the platform booked on their behalf. The
 *     cancelled row survives on the unique index, so there is no way back.
 *
 *  3. THE CANDIDATE LIST COMES IN; IT IS NOT BUILT HERE. A session belongs to a
 *     cohort and a subscription does not, so «all subscribers of this course»
 *     books the Saturday group's students into the Sunday group's room — the
 *     thing spec 021 is built to prevent. Callers start from
 *     `CohortDirectory::activeMemberIdsFor()` and narrow with this. Asked the
 *     other way round, a workspace-coverage plan returns a subscriber who is in
 *     no cohort of this course at all.
 *
 * ⚠️ AND IT IS BULK BY SIGNATURE, for the reason `CohortDirectory` writes down:
 * a per-row read is an N+1 by construction wherever a list is involved.
 */
interface SubscriptionDirectory
{
    /**
     * Which of these students held a live subscription covering this course, with
     * this session type, at this moment.
     *
     * @param  list<int>  $studentUserIds
     * @param  int|null  $cohortId  the session's group: a plan bought for something
     *                              wider does not reach one that is priced apart
     * @return list<int> the subset that did
     */
    public function subscriberIdsAmong(
        array $studentUserIds,
        int $courseId,
        string $sessionType,
        DateTimeInterface $moment,
        ?int $cohortId = null,
    ): array;

    /**
     * Whether a sellable plan reaches this course — optionally of one session
     * type only (spec 027 · FR-003).
     *
     * ⚠️ ONE BOOLEAN, AND THAT IS THE POINT. `PurchaseSubscription` collapses
     * «no plan», «switched off» and «priced by nobody yet» into a single Arabic
     * sentence on purpose, so that nothing tells a stranger which teachers have
     * a plan awaiting a price. This answers the same three cases with the same
     * one value, which is why it is safe on a payload every internet visitor
     * reads.
     *
     * The public course page needs it because the private-subscription
     * invitation may only appear when there is something to buy — and plans sit
     * behind `auth:sanctum` while that page is anonymous and server-rendered. A
     * button that is pressed and then refused is the defect spec 023 wrote its
     * refusal branch to avoid.
     */
    public function hasSellablePlanFor(int $courseId, ?string $sessionType = null): bool;

    /**
     * Whether this student's live group plan was bought for something wider than
     * a group that is priced apart — so joining would carry that plan into
     * sessions it was never sold for. False for somebody who holds the group's
     * own plan, and for somebody with no covering plan, who pays per session.
     */
    public function holdsOnlyWiderPlanFor(int $studentUserId, int $courseId, int $workspaceId, string $cohortUuid): bool;

    /**
     * The lowest sellable price a course's public page may show (review
     * 2026-10-09: the price was hidden until the last step of checkout).
     *
     * `private` — the cheapest one-to-one plan reaching the course. `cohorts` —
     * per group uuid asked about, the cheapest group plan the BUYER on that group
     * would be offered: its own plans when it has any, else the course's.
     * Null where nothing is sellable — «no plan», «inactive» and «unpriced» all
     * answer null alike. One query for the whole page.
     *
     * @param  list<string>  $cohortUuids
     * @return array{private: ?array{price_minor: int, currency: string, duration_days: ?int, session_count: ?int}, groups: array<string, ?array{price_minor: int, currency: string, duration_days: ?int, session_count: ?int}>}
     */
    public function startingPricesFor(int $courseId, array $cohortUuids): array;
}
