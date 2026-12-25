<?php

declare(strict_types=1);

namespace App\Modules\Marketplace\Actions\Public;

use App\Modules\Courses\Models\Course;
use App\Modules\Courses\Models\Lesson;
use App\Modules\LiveSessions\Enums\ClassSessionType;
use App\Modules\LiveSessions\Support\LeadTime;
use App\Modules\Marketplace\Models\AvailabilitySlot;
use App\Shared\Actions\Action;
use App\Shared\Contracts\CohortDirectory;
use App\Shared\Contracts\CohortScheduleDirectory;
use App\Shared\Contracts\SubscriptionDirectory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/**
 * One anonymous course, with its published tree.
 *
 * ⚠️ `publiclyListed()` IS THE ONLY TENANT GUARD ON THIS PATH, and it is not a
 * refinement of another one. `WorkspaceScope::apply()` adds no condition when
 * `WorkspaceContext::id()` is null, which it always is without an authenticated
 * user — so a public query written without this scope returns every workspace's
 * rows, drafts included. There is nothing underneath to catch it.
 *
 * ⚠️ THE KEY IS THE SLUG NOW, AND THE UUID STILL RESOLVES.
 *
 * This block used to say the opposite, correctly: `courses.slug` was unique per
 * (`workspace_id`, `slug`) — inside one workspace only — so two teachers naming
 * a course «الرياضيات ٣» produced the same slug and a public route with no
 * workspace to read could not tell them apart. `_000100_make_course_slug_platform_unique`
 * is what changed the key underneath that sentence, exactly as
 * `add_slug_to_teacher_profiles` did for `/teachers/{slug}` in 2026-08.
 *
 * The uuid is still accepted and is not a fallback for laziness: every link
 * shared before today is a uuid, and the page 308s to the canonical slug so the
 * two addresses do not split one page's ranking between them. Slug FIRST — a
 * single `OR` would return whichever row the database happened to hand back,
 * which is the defect the old sentence was written to prevent, wearing a
 * different key.
 */
class ReadPublicCourse extends Action
{
    public function __construct(
        private readonly CohortDirectory $cohorts,
        private readonly CohortScheduleDirectory $schedules,
        private readonly SubscriptionDirectory $subscriptions,
        private readonly LeadTime $lead,
    ) {}

    public function handle(string $key): ?Course
    {
        $course = Course::query()
            /*
            | ⚠️ DECLARED, AND «A GUEST ACTIVATES NO SCOPE» IS EXACTLY THE BLIND
            | SPOT (032 · T023).
            |
            | `WorkspaceScope` adds no condition when the context is null, so a
            | visitor read this correctly whether the bypass was here or not —
            | and a TEACHER SIGNED IN FROM ANOTHER WORKSPACE did not: their
            | context resolves from `users.last_workspace_id`, the scope bites,
            | and every public course page on the platform answered them the 404
            | that means «no such thing». Measured while building the preview
            | lesson door, which reuses this resolver.
            |
            | Nothing is widened: `publiclyListed()` below already requires the
            | course published and public, its teacher approved and listed, and
            | its workspace participating. The scope could only ever remove rows
            | that satisfy all four.
            */
            ->withoutWorkspaceScope()
            ->publiclyListed()
            ->where(function ($query) use ($key): void {
                // Grouped, or the OR escapes the `publiclyListed()` guard above
                // it and answers with somebody's draft — the top-level-`orWhere`
                // defect this tree has paid for in a retention sweep already.
                // ⛔ A uuid-shaped key looks up the UUID only (security scan
                // 2026-10-10, F11): a teacher could save a rival course's uuid as
                // their own slug, and the slug-first order handed them its link.
                $query->where(Str::isUuid($key) ? 'uuid' : 'slug', $key);
            })
            ->with([
                'subject:id,slug,name,icon',
                // ⚠️ The accessor's columns, not the attribute's name. `users`
                // has no `name` — it is composed from `first_name`/`last_name`,
                // so a constrained eager load naming `name` selects a column
                // that does not exist and every screen renders a blank. Six call
                // sites shipped that way in 010.
                'creator:id,first_name,last_name',
                // «تواصل مع المدرّس» opens the conversation with the course's
                // WORKSPACE, and names it by its type (2026-09-28).
                'workspace:id,uuid,name,type',
                // ⚠️ THE BYPASS IS PER MODEL, AND `teacher_profiles` IS TENANT
                // OWNED. Declared on the outer query it does NOT reach inside a
                // relation query — so for the signed-in foreign teacher above,
                // this eager load answered null and the page rendered with no
                // teacher on it. A 200 with a hole in it, which no 404 test can
                // see.
                'creator.teacherProfile' => fn ($query) => $query->withoutWorkspaceScope(),
                // The course's TEACHER (2026-09-30) — `creator` is whoever pressed
                // the button, an assistant included. The relation carries the bypass.
                'teacherProfile.user:id,first_name,last_name',
            ])
            ->withCount([
                // The same constraint the card uses: an unconstrained count adds
                // the teacher's drafts and their archive to a number a visitor
                // reads as «what I get», which is a draft item's existence
                // leaking as one integer.
                //
                // ⚠️ AND THE BYPASS AGAIN: a `withCount` is a subquery over
                // `lessons`, which runs Lesson's own global scope. Without it
                // the same reader is told the course has zero items and zero
                // students — the emptiest possible page, answered 200.
                'lessons as lessons_count' => fn ($query) => $query->withoutWorkspaceScope()->visibleToStudents(),
                'enrollments as enrolled_count' => fn ($query) => $query->withoutWorkspaceScope(),
            ])
            ->first();

        if ($course === null) {
            return null;
        }

        $course->setRelation('curriculumLessons', $this->publishedTree($course));

        // Named three times on the page; read once.
        Course::primeTeachers([$course]);

        return $course;
    }

    /**
     * The published tree, read through the SAME selector the enrolled student's
     * curriculum uses.
     *
     * `Lesson::visibleToStudents()` is that selector — three status conditions
     * plus `ReferenceIntegrity`, which drops an item whose exam or session has
     * been deleted. A second definition of «published» written here would agree
     * with it today and disagree the first time a status is added, and then the
     * marketplace shows a lesson the teacher has just archived, or hides one
     * they have just published.
     *
     * Ordering is by the same triplet `Enrollment::accessTo()` derives access
     * from — section, then chapter, then lesson — so the public reading order is
     * the order the course is actually taught in.
     *
     * @return Collection<int, Lesson>
     */
    private function publishedTree(Course $course): Collection
    {
        return Lesson::query()
            // The lessons are reached from a course already proven publicly
            // listed, and a guest has no workspace context for the global scope
            // to use anyway — so the bypass is explicit rather than accidental.
            ->withoutWorkspaceScope()
            ->where('lessons.course_id', $course->getKey())
            ->visibleToStudents()
            /*
            | ⚠️ `status` IS IN BOTH LISTS, AND ITS ABSENCE WAS A 500.
            |
            | A constrained eager load must name the columns the READER needs,
            | not the ones the screen prints — the `first_name`/`last_name` rule
            | from 010 reached from the opposite direction. `isPubliclyReadable()`
            | asks `isVisibleChain()`, which reads the parents' statuses; without
            | them `$chapter->status` is null and `null->isVisibleToStudents()`
            | takes the whole public course page down.
            */
            ->with([
                'section' => fn ($query) => $query->withoutWorkspaceScope()->select('id', 'title', 'order', 'status'),
                'chapter' => fn ($query) => $query->withoutWorkspaceScope()->select('id', 'title', 'order', 'section_id', 'status'),
            ])
            ->join('course_sections', 'course_sections.id', '=', 'lessons.section_id')
            ->join('course_chapters', 'course_chapters.id', '=', 'lessons.chapter_id')
            ->orderBy('course_sections.order')
            ->orderBy('course_chapters.order')
            ->orderBy('lessons.order')
            // Never `content`: a lesson's whole text, which this page does not show.
            ->select(array_map(static fn (string $column): string => 'lessons.'.$column, Lesson::LIST_COLUMNS))
            ->get();
    }

    /*
    | Spec 023 · US2 — the groups, merged with when they actually meet.
    |
    | ⚠️ THE SCHEDULE IS READ FROM `CohortScheduleDirectory`, NOT DERIVED HERE.
    | That contract has answered «when does this group meet» since 021 and the
    | student's own group picker reads it — a second derivation would agree with
    | it today and disagree the first time a session status is added, and then
    | the marketplace advertises a time the picker does not show. It is bulk by
    | signature for the reason a Resource runs once per row.
    |
    | ⚠️ AND A GROUP WITH NO SESSIONS YET GETS AN EMPTY LIST, never a missing
    | key — the screen says «لم تُجدول حصص بعد» rather than rendering nothing,
    | which reads as a broken section.
    |
    | @return list<array{uuid: string, name: string, description: string|null, status: string, schedule: list<string>, seats_left?: int}>
    */
    /** @return list<array<string, mixed>> */
    public function cohortsOf(Course $course): array
    {
        $cohorts = $this->cohorts->publicCohortsFor((int) $course->getKey());

        if ($cohorts === []) {
            return [];
        }

        $slots = $this->schedules->scheduleSlotsFor(array_map(
            static fn (array $cohort): int => $cohort['id'],
            $cohorts,
        ));

        return array_map(static function (array $cohort) use ($slots): array {
            $shape = [
                'uuid' => $cohort['uuid'],
                'name' => $cohort['name'],
                'description' => $cohort['description'],
                'status' => $cohort['status'],
                // Platform-zone text for the server render and crawlers…
                'schedule' => array_map(static fn (array $slot): string => $slot['label'], $slots[$cohort['id']] ?? []),
                // …and the same slots as instants, drawn on the VISITOR's clock
                // by the browser (owner decision 2026-09-26).
                'schedule_slots' => array_map(static fn (array $slot): string => $slot['at'], $slots[$cohort['id']] ?? []),
                /*
                | ⚠️ COPIED EXPLICITLY, BECAUSE THIS SHAPE IS AN ALLOWLIST OF
                | KEYS AND NOT A SPREAD (027 · FR-002). The directory answered
                | `is_joinable` and this assembly quietly dropped it — every
                | subscribe button in the product would have been absent, and
                | `PublicExposureTest` cannot see it: that test fails on a key
                | that is not ALLOWED, never on one that is MISSING.
                */
                'is_joinable' => $cohort['is_joinable'],
            ];

            /*
            | ⚠️ ABSENT, NOT ZERO (FR-012). A group with no declared ceiling has
            | no number of seats left: «غير محدود» is not a quantity, and a zero
            | printed there reads as «ممتلئة» — the opposite of what it means.
            */
            if ($cohort['seats_left'] !== null) {
                $shape['seats_left'] = $cohort['seats_left'];
            }

            return $shape;
        }, $cohorts);
    }

    /**
     * هل اكتملَ الكورس؟ (٠٣٤ · FR-023 · T051)
     *
     * ⚠️ **مُفوَّضةٌ إلى الدليل، لا مشتقّةٌ من المجموعاتِ المحمَّلةِ فوقَها.**
     * الاشتقاقُ هنا ممكنٌ — `status !== 'archived' && seats_left !== 0` — وهو
     * **إملاءٌ ثانٍ** للشرطِ الذي يحرسُ بابَ الشراء: بطاقةٌ تقولُ «مكتمل» وبابٌ
     * يبيع، أو العكس. والفرقُ ليسَ نظريّاً: قائمةُ المجموعاتِ العامّةُ مُرشَّحةٌ
     * على الملكيّةِ لا على الحالة، و«صالحةٌ للانضمام» (مفتوحةٌ وغيرُ مكتمِلة)
     * غيرُ «صالحةٍ للإسناد» (غيرُ مؤرشَفةٍ وغيرُ مكتمِلة) — وهما اللذانِ اختلطا
     * أربعَ مرّاتٍ قبلَ FR-030.
     *
     * والكلفةُ استعلامانِ مفهرسانِ على صفحةٍ تقرأُ أضعافَهما، والثمنُ المقابلُ
     * شاشةٌ تُخالِفُ البابَ الذي تُرسِلُ إليه.
     */
    public function isFull(Course $course): bool
    {
        return $this->cohorts->courseIsFull((int) $course->getKey());
    }

    /**
     * Whether «سجّل مجاناً» may be drawn — the free-enrolment door's OWN question.
     *
     * ⛔ `Course::isFree()` — the teacher's explicit «كورس مجاني» and nothing
     * else (owner decision 2026-09-25), never a price and never the absence of
     * a plan. `EnrollmentController::enroll()` refuses on exactly this helper,
     * so the button and the door agree.
     */
    public function freeEnrollment(Course $course): bool
    {
        return $course->isFree();
    }

    /**
     * Whether the private-subscription invitation may be shown (FR-003).
     *
     * ⚠️ THE SERVER ANSWERS THIS OR NOBODY CAN. The invitation is only honest
     * when the teacher has both declared hours and a priced one-to-one plan —
     * and plans live behind `auth:sanctum` while this page is anonymous and
     * server-rendered. Left to the browser it becomes either a button that is
     * pressed and refused with «هذه الباقة غير متاحة», or FR-002's two-spellings
     * defect reintroduced one requirement below FR-002.
     *
     * ⚠️ AND IT LEAKS NOTHING. Three distinguishable states — no plan, plan
     * switched off, plan awaiting a price — collapse into this one false, which
     * is exactly the collapse `PurchaseSubscription` performs for the same
     * reason: telling them apart says which teachers have a plan waiting.
     *
     * The availability read is cheap and comes first: most courses have a plan
     * and the slots table is the smaller question.
     */
    /**
     * How far ahead a private hour may be asked for, in minutes.
     *
     * ⚠️ READ FROM THE SAME CLASS `RequestPrivateSession` REFUSES WITH. The slot
     * picker starts counting from it, so the page never offers an hour the door
     * then answers «اختر موعداً يبدأ بعد…». An operational NUMBER, not a price:
     * it says nothing about any teacher and leaks nothing.
     */
    public function privateSessionLeadMinutes(): int
    {
        return $this->lead->minutes();
    }

    /**
     * The page's prices — {@see SubscriptionDirectory::startingPricesFor()}.
     *
     * @param  list<string>  $cohortUuids
     * @return array{private: ?array{price_minor: int, currency: string, duration_days: ?int, session_count: ?int}, groups: array<string, ?array{price_minor: int, currency: string, duration_days: ?int, session_count: ?int}>}
     */
    public function startingPrices(Course $course, array $cohortUuids): array
    {
        return $this->subscriptions->startingPricesFor((int) $course->getKey(), $cohortUuids);
    }

    public function privateSubscriptionAvailable(Course $course): bool
    {
        // The course's teacher, never its creator — {@see Course::teacherProfileForListing()}.
        $teacherProfileId = $course->teacherProfileForListing()?->getKey();

        if ($teacherProfileId === null) {
            return false;
        }

        $hasHours = AvailabilitySlot::query()
            // The slot belongs to the teacher's workspace and the reader here is
            // nobody at all — `WorkspaceScope` adds no condition for a guest, so
            // this is declared rather than relied upon.
            ->withoutWorkspaceScope()
            ->where('teacher_profile_id', $teacherProfileId)
            ->exists();

        if (! $hasHours) {
            return false;
        }

        return $this->subscriptions->hasSellablePlanFor(
            (int) $course->getKey(),
            ClassSessionType::Individual->value,
        );
    }
}
