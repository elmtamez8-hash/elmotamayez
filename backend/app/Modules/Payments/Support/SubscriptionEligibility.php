<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Courses\Models\Course;
use App\Modules\LiveSessions\Enums\ClassSessionType;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\Payments\Enums\PlanCoverage;
use App\Modules\Payments\Models\Plan;
use App\Modules\Payments\Models\Subscription;
use App\Shared\Contracts\CohortDirectory;
use App\Shared\Contracts\SubscriptionDirectory;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Support\Collection;

/**
 * What a live subscription opens (T093 · FR-026 · FR-028).
 *
 * ⚠️ COVERAGE IS READ THROUGH THE COURSE, NEVER FROM A LIST STORED ON THE PLAN.
 * A `workspace` plan covers whatever that teacher publishes TODAY — so a course
 * added next week is included without anybody editing a row, and a course
 * deleted or unpublished drops out of the coverage while the subscription stays
 * alive on the rest (data-model §٧'s edge case). Materialising the list at
 * purchase would freeze a catalogue that is meant to move, and would have to
 * answer «what happens to the subscription» every time a teacher archives
 * anything.
 *
 * ⚠️ A COURSE-LEVEL «YES» IS NOT A SESSION-LEVEL «YES», AND THE DIFFERENCE IS
 * `session_type`. A teacher's price changes with the size of the room, so a plan
 * priced for a group of eight must not silently cover one-to-one hours at the
 * same money. {@see self::coveringSession()} matches the type; the course-level
 * read below deliberately does not, because opening a lesson's CONTENT has no
 * room size to compare against.
 *
 * ⛔ THE BOOKING DOOR ASKS WITH THE ROOM SIZE AND THE SESSION'S DATE (2026-09-23).
 * The withholding lift and the credit hold used to ask course-level and on
 * `now()`, and the old note here said the gap «self-corrects at the next
 * booking» — it did not: the lift waived the refusal, no hold was placed, the
 * charge debited past the floor, and nothing ever refused the next one. A
 * group-only subscriber booked one-to-one lessons down to −5. The type travels
 * as a string, the precedent `hasSellablePlanFor()` set, so no LiveSessions
 * enum enters a shared contract.
 */
class SubscriptionEligibility implements SubscriptionDirectory
{
    /** Orders placed before this day were sold as reaching every group. */
    private const string PRICED_APART_SINCE = '2026-12-26 00:00:00';

    /*
    | ⚠️ `CoveredCourses` AND NOT THE COHORT DIRECTORY DIRECTLY. This class is the
    | hot path — asked twice on every booking — and it must stay free of any
    | knowledge of how a cohort uuid becomes a course. One class answers that, and
    | a second spelling here is the divergence every reader of this repository has
    | already paid for once.
    */
    public function __construct(
        private readonly CoveredCourses $covered,
        private readonly PlanReach $reach,
        private readonly CohortDirectory $cohorts,
    ) {}

    /**
     * Every live subscription this student holds, newest window last.
     *
     * ⚠️ ONE READ, AND EVERY CALLER BELOW FILTERS IT IN MEMORY. A student holds
     * one or two of these, and the alternative is a query per course at the
     * door — `isWithheld` is asked by `IssueJoinTicket` on every `join`.
     *
     * ⚠️ THIS USED TO SAY «on every presence heartbeat», AND IT IS NO LONGER
     * TRUE: `BroadcastController::presence()` asks `RoomRevocation` now, which
     * asks nothing about money (2026-09-15). The reasoning survives the move —
     * a query per course is still the wrong shape at a door — but the number it
     * was arguing against is gone.
     *
     * ⚠️ `withoutWorkspaceScope()` IS REQUIRED, NOT DEFENSIVE. This is asked
     * about a student, and a student is a member of no workspace: the context is
     * null, so the scope adds nothing here — but it is ALSO asked from the panel,
     * where the reader's workspace is a real number that would hide every other
     * teacher's subscription from a platform report.
     *
     * @return Collection<int, Subscription>
     */
    public function liveFor(int $studentUserId, ?DateTimeInterface $moment = null): Collection
    {
        /*
        | ⚠️ THE ORDER IS LOADED BESIDE THE PLAN, AND ITS BYPASS IS ITS OWN. The
        | subscription query is already unscoped, and that says nothing about the
        | relation query underneath: a nested eager load runs the RELATED model's
        | global scope, so a plain `->with('order')` returns null for every row
        | outside the reader's own workspace — which for a student is every row,
        | and for a panel reader is every other teacher's. {@see self::reaches()}
        | then reads that null as «no course named» and falls through to the
        | directory, quietly paying the query this eager load exists to save.
        */
        return Subscription::query()
            ->withoutWorkspaceScope()
            ->where('student_user_id', $studentUserId)
            ->liveOn($moment ?? now())
            ->with(['plan', 'order' => fn ($order) => $order->withoutWorkspaceScope()])
            ->get();
    }

    /**
     * Whether anything this student holds opens this course's content.
     */
    public function coversCourse(
        int $studentUserId,
        int $courseId,
        ?DateTimeInterface $moment = null,
        ?string $sessionType = null,
        ?int $cohortId = null,
    ): bool {
        /*
        | ⚠️ THE SUBSCRIPTIONS ARE READ FIRST, AND THE ORDER IS THE WHOLE COST.
        | This sits at the top of `refusalFor()`, which every money refusal in
        | the product asks — the booking door, the room door, a high-value file,
        | and the nightly sweep walking every booked seat — and almost none of
        | those students holds a subscription. Reading the course first spends a
        | query on every one of them to answer a question the empty list below
        | settles for free.
        |
        | ⚠️ AND IT USED TO NAME THE PRESENCE HEARTBEAT, WHICH NO LONGER REACHES
        | HERE (2026-09-15): the beat asks `RoomRevocation`, which asks nothing
        | about money. A docblock citing a measurement must be re-measured when
        | the code around it moves, or it describes the world before itself.
        */
        $live = $this->liveFor($studentUserId, $moment);

        // Asked about a SEAT, the room size has to match as well — see the class
        // docblock. Asked about content (no type), any plan on the course opens it.
        if ($sessionType !== null) {
            $live = $live->filter(fn (Subscription $subscription): bool => $subscription->plan?->session_type?->value === $sessionType);
        }

        if ($live->isEmpty()) {
            return false;
        }

        $course = Course::query()->withoutWorkspaceScope()->find($courseId);

        if ($course === null) {
            return false;
        }

        $ownPlans = null;

        return $live->contains(function (Subscription $subscription) use ($course, $cohortId, &$ownPlans): bool {
            return $this->reaches($subscription, $course) && $this->reachesCohort($subscription, $course, $cohortId, $ownPlans);
        });
    }

    /**
     * The course ids a student's subscriptions open, out of a list.
     *
     * The bulk form, for the same reason `AccountStanding` carries one: a
     * per-course call inside a loop is the N+1 the panel's query budget forbids.
     *
     * @param  list<int>  $courseIds
     * @return list<int>
     */
    public function coveredCourseIds(int $studentUserId, array $courseIds, ?DateTimeInterface $moment = null): array
    {
        if ($courseIds === []) {
            return [];
        }

        $live = $this->liveFor($studentUserId, $moment);

        if ($live->isEmpty()) {
            return [];
        }

        $courses = Course::query()->withoutWorkspaceScope()->whereIn('id', $courseIds)->get();

        $covered = [];

        foreach ($courses as $course) {
            if ($live->contains(fn (Subscription $subscription): bool => $this->reaches($subscription, $course))) {
                $covered[] = (int) $course->getKey();
            }
        }

        return $covered;
    }

    /**
     * The subscription that pays for this seat, or null when nothing does.
     *
     * Matches the ROOM SIZE as well as the course — see the class docblock. The
     * session's own date is the moment asked about, not `now()`: a delivery is
     * charged when the event fires, which can be minutes or a sweep later, and a
     * subscription that ran out overnight still paid for yesterday's lesson.
     */
    public function coveringSession(int $studentUserId, ClassSession $session): ?Subscription
    {
        $course = $session->course;

        if ($course === null) {
            return null;
        }

        $ownPlans = null;

        return $this->liveFor($studentUserId, $session->starts_at)
            ->first(function (Subscription $subscription) use ($course, $session, &$ownPlans): bool {
                return $this->reaches($subscription, $course)
                    && $subscription->plan?->session_type === $session->type
                    && $this->reachesCohort($subscription, $course, $session->cohort_id, $ownPlans);
            });
    }

    /**
     * The bulk form of the above, for a whole room in one read.
     *
     * ⚠️ THE CHARGE PATH ASKS THIS ONCE PER SESSION, NEVER ONCE PER SEAT. Thirty
     * students in one class share the course, the workspace and the moment;
     * `ChargeSessionSeats` already had to learn that lesson for the billing mode,
     * the exam window and the workspace row, and this is the same shape.
     *
     * @param  list<int>  $studentUserIds
     * @return array<int, Subscription> keyed by student id
     */
    public function coveringSessionFor(array $studentUserIds, ClassSession $session): array
    {
        $course = $session->course;

        if ($course === null || $studentUserIds === []) {
            return [];
        }

        $subscriptions = Subscription::query()
            ->withoutWorkspaceScope()
            ->whereIn('student_user_id', $studentUserIds)
            ->where('workspace_id', $session->workspace_id)
            ->liveOn($session->starts_at)
            ->with(['plan', 'order' => fn ($order) => $order->withoutWorkspaceScope()])
            ->get();

        $covering = [];
        $ownPlans = null;

        foreach ($subscriptions as $subscription) {
            if (isset($covering[(int) $subscription->student_user_id])) {
                continue;
            }

            if (! $this->reaches($subscription, $course)) {
                continue;
            }

            if ($subscription->plan?->session_type !== $session->type) {
                continue;
            }

            if (! $this->reachesCohort($subscription, $course, $session->cohort_id, $ownPlans)) {
                continue;
            }

            $covering[(int) $subscription->student_user_id] = $subscription;
        }

        return $covering;
    }

    /**
     * {@inheritDoc}
     *
     * ⚠️ THE SESSION TYPE IS MATCHED HERE AND THE COURSE-LEVEL READ ABOVE DOES
     * NOT MATCH IT. A seat has a room size; a lesson's content does not. This is
     * the seat question, so a group plan does not claim a one-to-one hour.
     */
    public function subscriberIdsAmong(
        array $studentUserIds,
        int $courseId,
        string $sessionType,
        DateTimeInterface $moment,
        ?int $cohortId = null,
    ): array {
        if ($studentUserIds === []) {
            return [];
        }

        $course = Course::query()->withoutWorkspaceScope()->find($courseId);

        if ($course === null) {
            return [];
        }

        /*
        | ⚠️ `liveOn($moment)` AND NOT `liveOn(now())`. The whole reason this
        | parameter exists: a session scheduled today for next month must be
        | judged against the window as it will stand THEN, or the platform books
        | a seat it will later charge a credit for.
        */
        $subscriptions = Subscription::query()
            ->withoutWorkspaceScope()
            ->whereIn('student_user_id', $studentUserIds)
            ->where('workspace_id', $course->workspace_id)
            ->liveOn($moment)
            ->with(['plan', 'order' => fn ($order) => $order->withoutWorkspaceScope()])
            ->get();

        $covered = [];
        $ownPlans = null;

        foreach ($subscriptions as $subscription) {
            if (! $this->reaches($subscription, $course)) {
                continue;
            }

            if ($subscription->plan?->session_type->value !== $sessionType) {
                continue;
            }

            if (! $this->reachesCohort($subscription, $course, $cohortId, $ownPlans)) {
                continue;
            }

            $covered[(int) $subscription->student_user_id] = true;
        }

        return array_map(intval(...), array_keys($covered));
    }

    /**
     * {@inheritDoc}
     */
    public function hasSellablePlanFor(int $courseId, ?string $sessionType = null): bool
    {
        $course = Course::query()->withoutWorkspaceScope()->find($courseId);

        if ($course === null) {
            return false;
        }

        /*
        | ⛔ THE COURSE'S GROUPS ARE ANCHORS TOO, AND WITHOUT THEM A COURSE SOLD
        | ONLY IN GROUPS READS AS FREE. This answer is what
        | the free-enrolment door used to read (until 2026-09-25, when «free»
        | became the teacher's explicit flag), so a teacher whose every price was
        | written per group was giving that course away — and the public page's
        | private-subscription invitation still reads it.
        |
        | ⚠️ THE UUIDS COME FROM THE DIRECTORY, NEVER FROM A JOIN ON `cohorts`.
        | That table is Learning's and this module may not name it; the contract
        | is the whole of the crossing.
        |
        | ⚠️ AND THE PREDICATE ITSELF IS {@see PlanReach}, CALLED FROM HERE AND
        | FROM THE COHORT BRIDGE. A parallel arm written out here would be a
        | third spelling of the coverage rule, which is the divergence FR-016
        | exists over — and it is where the grouping parentheses that used to be
        | commented at this very line now live.
        */
        $anchors = array_values(array_unique(array_merge(
            [(string) $course->uuid],
            $this->cohorts->cohortUuidsFor($courseId),
        )));

        return $this->reach
            ->reaching([(int) $course->workspace_id], $anchors, $sessionType)
            ->exists();
    }

    /**
     * {@inheritDoc}
     *
     * ⚠️ THE SAME CHOICE `ListPlans` MAKES FOR THE BUYER, read from one query: a
     * group's OWN plans (any plan naming it, sellable or not) REPLACE the
     * course's (036 · FR-016) — so a group whose own plans are all switched off
     * shows no price, exactly as it is sold nothing. Course-level means a
     * workspace plan or one naming the course, as `ListPlans` filters.
     */
    public function startingPricesFor(int $courseId, array $cohortUuids): array
    {
        $course = Course::query()->withoutWorkspaceScope()->find($courseId);

        if ($course === null) {
            return ['private' => null, 'groups' => array_fill_keys($cohortUuids, null)];
        }

        $courseUuid = (string) $course->uuid;
        $plans = $this->reach->covering([(int) $course->workspace_id], [$courseUuid, ...$cohortUuids])->get();

        $sellable = static fn (Plan $plan): bool => $plan->is_active && $plan->price_minor !== null;
        $courseLevel = $plans->filter(fn (Plan $plan): bool => $sellable($plan)
            && ($plan->coverage_type === PlanCoverage::Workspace || $plan->coverage_uuid === $courseUuid));

        $cheapest = static function (Collection $candidates, string $sessionType): ?array {
            /** @var Plan|null $plan */
            $plan = $candidates
                ->filter(fn (Plan $plan): bool => $plan->session_type->value === $sessionType)
                // ponytail: compared in minor units across the workspace's plans,
                // which share its one currency; mixed currencies would need a rate.
                ->sortBy('price_minor')
                ->first();

            return $plan === null ? null : [
                'price_minor' => (int) $plan->price_minor,
                'currency' => $plan->currency,
                'duration_days' => $plan->duration_days,
                'session_count' => $plan->session_count,
            ];
        };

        $cohorts = [];

        foreach ($cohortUuids as $cohortUuid) {
            $own = $plans->filter(fn (Plan $plan): bool => $plan->coverage_uuid === $cohortUuid);
            $cohorts[$cohortUuid] = $cheapest($own->isNotEmpty() ? $own->filter($sellable) : $courseLevel, 'group');
        }

        return ['private' => $cheapest($courseLevel, 'individual'), 'groups' => $cohorts];
    }

    public function holdsOnlyWiderPlanFor(int $studentUserId, int $courseId, int $workspaceId, string $cohortUuid): bool
    {
        $ownPlanIds = $this->reach->ownPlanIds($workspaceId, $cohortUuid);

        if ($ownPlanIds === [] || ! $this->coversCourse($studentUserId, $courseId, sessionType: 'group')) {
            return false;
        }

        return ! $this->liveFor($studentUserId)
            ->contains(fn (Subscription $subscription): bool => in_array((int) $subscription->plan_id, $ownPlanIds, true));
    }

    /**
     * Whether a plan bought for something wider still reaches THIS group.
     *
     * A group priced apart is paid for with its own plan or per session (owner
     * decision 2026-12-24). The buyer keeps what they bought: an order placed
     * before the rule, or before the group had a plan of its own, still reaches
     * it, and so does one that names this very group.
     *
     * Costs nothing until a live plan bought since the rule is in hand; the
     * group's plans are then read once per question, through `$ownPlans`.
     *
     * @param  array{uuid: string, plans: array<int, CarbonInterface>}|null  $ownPlans
     */
    private function reachesCohort(Subscription $subscription, Course $course, ?int $cohortId, ?array &$ownPlans): bool
    {
        if ($cohortId === null || $subscription->plan?->session_type !== ClassSessionType::Group) {
            return true;
        }

        $boughtAt = $subscription->order->created_at ?? $subscription->created_at;

        if ($boughtAt === null || $boughtAt->lt(self::PRICED_APART_SINCE)) {
            return true;
        }

        if ($ownPlans === null) {
            $uuid = (string) ($this->cohorts->uuidsFor([$cohortId])[$cohortId] ?? '');
            $plans = [];

            foreach ($this->reach->naming([(int) $course->workspace_id], [$uuid])->get(['id', 'created_at']) as $plan) {
                $plans[(int) $plan->getKey()] = $plan->created_at ?? $boughtAt;
            }

            $ownPlans = ['uuid' => $uuid, 'plans' => $plans];
        }

        if ($ownPlans['plans'] === [] || isset($ownPlans['plans'][(int) $subscription->plan_id])) {
            return true;
        }

        if (($subscription->order->metadata['cohort_uuid'] ?? null) === $ownPlans['uuid']) {
            return true;
        }

        return $boughtAt->lt(min($ownPlans['plans']));
    }

    /**
     * The coverage predicate itself, in one place.
     *
     * ⚠️ AN UNPUBLISHED OR DELETED COURSE FALLS OUT OF COVERAGE AND THE
     * SUBSCRIPTION SURVIVES ON THE REST (data-model §٧). Cancelling the whole
     * subscription would punish the student for the teacher's editing, and
     * leaving the course covered would sell access to something withdrawn.
     */
    private function reaches(Subscription $subscription, Course $course): bool
    {
        if ((int) $subscription->workspace_id !== (int) $course->workspace_id) {
            return false;
        }

        if ($course->status !== 'published') {
            return false;
        }

        $plan = $subscription->plan;

        if ($plan === null) {
            return false;
        }

        /*
        | ⛔ `return $plan !== null` WAS THE WHOLE TEST FOR EVERY NON-COURSE PLAN,
        | and the third coverage turned that into «a group subscription covers
        | every course this teacher has, for its whole life». Workspace coverage
        | really does mean all of them; group coverage means exactly one.
        |
        | ⚠️ AND THIS IS A HOT PATH — asked twice on every booking — so nothing
        | below costs a query in the ordinary case: the workspace arm answers off
        | the plan row already loaded, and the two narrow ones answer off the
        | order row loaded beside it. The directory is reached only when that
        | column is empty.
        */
        if ($plan->coverage_type === PlanCoverage::Workspace) {
            return true;
        }

        /*
        | ⚠️ THE ORDER'S OWN COLUMN ANSWERS FIRST, AND THE DIRECTORY IS THE
        | EMERGENCY EXIT BEHIND IT — never «empty means no». `orders.course_id` is
        | written at purchase from exactly this question ({@see CoveredCourses}),
        | so for a group plan it already holds the cohort's course and the answer
        | costs no query at all: the row is eager-loaded beside the plan, once per
        | read. Asking the directory instead is one cohort lookup PER SUBSCRIBER,
        | and `coveringSessionFor()` runs this over a whole room.
        |
        | ⛔ AND `subscriptions` CARRIES NEITHER `course_id` NOR `cohort_id`. The
        | order is the only row in the chain that names what was bought, which is
        | why this reads through the relation rather than a column on the
        | subscription — a column an earlier plan for this claimed existed, and
        | which does not.
        |
        | ⚠️ A NULL IS NOT A REFUSAL. Workspace coverage writes no course id and
        | any subscription older than that writing has none, so a null falls
        | through to the plan's own coverage instead of answering «no» — which
        | would close a course the student paid for, silently, for every row that
        | predates this line.
        |
        | ⚠️ AND THE BUYER KEEPS WHAT THEY BOUGHT. A teacher who repoints a plan
        | at another course or another group after a sale moves the plan, not the
        | subscription: the order still names the course that was paid for. That
        | is deliberate, and it is the opposite of the workspace case one branch
        | above, where the catalogue is meant to move under the subscription.
        */
        $orderCourseId = $subscription->order?->course_id;

        if ($orderCourseId !== null) {
            return (int) $orderCourseId === (int) $course->getKey();
        }

        $covered = $this->covered->courseUuid($plan);

        return $covered !== null && $covered === $course->uuid;
    }
}
