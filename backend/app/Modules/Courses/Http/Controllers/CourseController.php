<?php

declare(strict_types=1);

namespace App\Modules\Courses\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Courses\Actions\ChangeCourseStatus;
use App\Modules\Courses\Actions\CreateCourse;
use App\Modules\Courses\Actions\PublishCourse;
use App\Modules\Courses\Actions\ReviewCoursePromoVideo;
use App\Modules\Courses\Actions\SetCoursePromoVideo;
use App\Modules\Courses\DTOs\CreateCourseDTO;
use App\Modules\Courses\Enums\CourseStatus;
use App\Modules\Courses\Enums\CourseVisibility;
use App\Modules\Courses\Http\Requests\CreateCourseRequest;
use App\Modules\Courses\Http\Requests\ReviewPromoVideoRequest;
use App\Modules\Courses\Http\Requests\UpdateCourseRequest;
use App\Modules\Courses\Http\Resources\CourseResource;
use App\Modules\Courses\Models\Course;
use App\Modules\Courses\Models\Lesson;
use App\Modules\Courses\Support\LessonAudience;
use App\Modules\Courses\Support\SubjectResolver;
use App\Modules\Marketplace\Models\Subject;
use App\Modules\Tenancy\Support\Permissions;
use App\Modules\Tenancy\Support\Roles;
use App\Shared\Contracts\AssistantScopeDirectory;
use App\Shared\Contracts\CohortDirectory;
use App\Shared\Contracts\EnrollmentDirectory;
use App\Shared\Support\WorkspaceContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CourseController extends Controller
{
    /** The most rows one read of the course list returns — see `index()`. */
    private const PAGE_CEILING = 200;

    /**
     * The teacher's own courses.
     *
     * ⚠️ THE ENVELOPE WAS BEING DROPPED. `response()->json(Resource::collection($paginator))`
     * never calls `toResponse()`, so `links` and `meta` vanished in silence and
     * every reader sat on page one with nothing saying there was a page two —
     * the defect `/enrollments` and `/cms/articles` were each fixed for. The
     * shape changes from a bare array to `{data, links, meta}`; every caller in
     * `frontend/src` already reads `res.data ?? []`, which on a bare array is
     * `undefined`, so they were all reading the fix's shape already.
     */
    public function index(Request $request, CohortDirectory $cohorts, AssistantScopeDirectory $assistants): JsonResponse
    {
        $this->authorize('viewAny', Course::class);

        $searchTerm = $request->string('search')->toString();

        /*
        | ⚠️ THE PAGE ASKS FOR ITS OWN SIZE, AND THE CEILING IS THE POINT.
        | The management screen filters by stage and subject in the browser over
        | the whole set — facets built from one page of fifteen offer only what
        | that page happens to contain, which is a filter that lies. Measured
        | 2026-09-09: the largest workspace on the platform holds 82 courses and
        | every other one holds four or fewer.
        |
        | ponytail: 200 is a real ceiling, and the client is told when it bites
        | (`meta.total` against what it received). Past that the honest fix is a
        | server-side filter with facets computed over the whole set — not a
        | bigger number.
        */
        $perPage = min(max($request->integer('per_page', 15), 1), self::PAGE_CEILING);

        [$publishedOnly, $scoped, $teacher, $enrolled] = $this->readerLimits($request, $assistants);

        /*
        | ⚠️ A CONFINED READER NEVER SEARCHES THROUGH SCOUT — nor does the owner's
        | «by teacher» filter (spec 043), for the same reason: the database answers. `id` is not one of
        | the Course index's `filterableAttributes` (config/scout.php), so a
        | `whereIn('id', …)` on the engine is a Meilisearch 400 in production and
        | green on the suite's null driver; and filtering in `->query()` runs
        | after the engine paginated, so the counts would lie. A scope is a
        | handful of courses — the database answers it directly.
        */
        if ($searchTerm !== '' && ! $publishedOnly && $scoped === null && $teacher === null) {
            // Scout queries the search engine directly, outside the WorkspaceScope
            // global scope — constrain it or the page is filled with other tenants'
            // hits that then get filtered out during hydration.
            // The id alone comes back: Scout hydrates the rows from the database.
            $search = Course::search($searchTerm)->options(['attributesToRetrieve' => ['id']]);

            $workspaceId = app(WorkspaceContext::class)->id();
            if ($workspaceId !== null) {
                $search->where('workspace_id', $workspaceId);
            }

            /*
            | ⚠️ **`query()` لأنّ الترطيبَ هو ما يُحمِّلُ السمة.** Scout يسألُ
            | المحرّكَ عن المعرّفاتِ ثمّ يجلبُ الصفوفَ باستعلامِ Eloquent، وهذا
            | المُغلَقُ هو المنفذُ الوحيدُ إليه. وبدونِه يخرجُ `has_sessions`
            | **false** لكلِّ صفٍّ في نتائجِ البحثِ وحدَها — نصفٌ صامتٌ من
            | الحقيقة، وهو بعينِه شكلُ العطلِ الذي يُصلِحُه هذا الفرع.
            */
            /*
            | ⚠️ **و`with('subject')` هنا كذلك، وغيابُه لم يكنْ N+1 بل صمتاً.**
            | `CourseResource` يقرأُ المادّةَ بـ`whenLoaded`، فالفرعُ غيرُ
            | المُحمَّلِ لا يُكلِّفُ استعلاماً زائداً — **يُسقِطُ المفتاحَ من كلِّ
            | صفٍّ في نتائجِ البحثِ وحدَها**، وهي عائلةُ «ميزانيّةُ الاستعلاماتِ
            | لا ترى تحميلاً محذوفاً بجوارِ `whenLoaded`» المسجَّلةُ في هذا
            | المستودع. والفرعُ الآخَرُ تحتَه يُحمِّلُها منذُ البداية.
            */
            $courses = $search
                ->query(fn ($query) => $query->with('subject')->withExists('classSessions'))
                ->paginate($perPage);
        } else {
            $courses = $this->listQuery($publishedOnly, $scoped, $searchTerm, $teacher, $enrolled)
                ->with('subject')
                // بُولِيّ واحد، لا فصلٌ دراسيٌّ من الحصصِ يُحمَّلُ ليُعَدَّ لا شيء.
                ->withExists('classSessions')
                ->paginate($perPage);
        }

        /*
        | ⚠️ ONE READ FOR THE WHOLE PAGE, ASKED THROUGH THE CONTRACT.
        | `Modules/Courses` may not reach into `Modules/Learning` — the cohort is
        | Learning's model — and a per-row read inside `CourseResource` would be
        | one query per course plus one schedule read per course.
        */
        // `items()`, not `getCollection()`: Scout's paginator is typed as the
        // CONTRACT, which declares only the first of the two.
        $items = $courses->items();

        // Who teaches each row, for an owner with co-teachers: two loads and
        // `primeCreatorTeaches()`'s two reads for the page, never one per row.
        (new EloquentCollection($items))->load(['creator', 'teacherProfile.user', 'teacher']);
        Course::primeCreatorTeaches($items);

        $byCourse = $cohorts->teacherCohortsFor(
            array_values(array_map(fn (Course $course): int => (int) $course->getKey(), $items)),
        );

        /*
        | ONE render per row: the stamped resources replace the collection's own
        | before it is resolved, rather than resolving the page and then every
        | row again (CommonMark ran twice per description). `$collection` is
        | public, and `response()->getData(true)` still carries the paginator's
        | `links` and `meta`; `ResourceCollection` resolves each row through
        | `resolve()`, so a `whenLoaded` MissingValue (`sections`) is filtered.
        */
        $collection = CourseResource::collection($courses);
        $collection->collection = collect(array_map(
            fn (Course $course): CourseResource => CourseResource::make($course)
                ->asListRow()
                ->withCohorts($byCourse[(int) $course->getKey()] ?? [])
                ->withTeacherName($course->teacherUser()?->name),
            $items,
        ));

        $payload = $collection->response()->getData(true);

        return response()->json($payload);
    }

    /**
     * The courses a PICKER offers — `{uuid, title, status, is_free}` and nothing
     * else. Every picker used to ask the index at `per_page=200` for the whole
     * authoring row (the Markdown source and its render, the groups, the
     * teacher) to read a uuid and a title.
     *
     * ⛔ THE SAME LIST AS THE INDEX, FROM THE SAME BUILDER — `readerLimits()` and
     * `listQuery()` — never a second spelling of the predicate: a picker that
     * named a course the management list hides is a confined assistant shown
     * another teacher's course. Up to the index's own ceiling, newest first.
     */
    public function options(Request $request, AssistantScopeDirectory $assistants): JsonResponse
    {
        $this->authorize('viewAny', Course::class);

        [$publishedOnly, $scoped, , $enrolled] = $this->readerLimits($request, $assistants);

        return response()->json([
            'data' => $this->listQuery($publishedOnly, $scoped, '', null, $enrolled)
                // `isFree()` reads `is_free_enrollment` alone.
                ->select(['id', 'uuid', 'title', 'status', 'is_free_enrollment'])
                ->limit(self::PAGE_CEILING)
                ->get()
                ->map(fn (Course $course): array => [
                    'uuid' => (string) $course->uuid,
                    'title' => (string) $course->title,
                    'status' => (string) $course->status,
                    'is_free' => $course->isFree(),
                ])
                ->all(),
        ]);
    }

    /**
     * Who may see which rows of the course list — shared by `index()` and
     * `options()`, so the two can never disagree.
     *
     * @return array{0: bool, 1: list<int>|null, 2: string|null, 3: list<int>|null}
     */
    private function readerLimits(Request $request, AssistantScopeDirectory $assistants): array
    {
        /*
        | ⛔ `viewAny` IS `COURSES_VIEW`, AND THE STUDENT ROLE HOLDS IT — so a
        | student member of a workspace read every DRAFT course here. Whoever
        | cannot edit a course sees the published ones only, the same line
        | `CoursePolicy::view()` draws: the workspace question is about drafts.
        */
        $user = $this->currentUser($request);
        $publishedOnly = ! $user->can(Permissions::COURSES_UPDATE);

        /*
        | ⛔ A CONFINED ASSISTANT LISTS THE COURSES THEY WERE GIVEN, NOT THE
        | WORKSPACE'S. `CoursePolicy::update()` refused them the far course while
        | this list still named it, drafts and all. `null` is «not confined» (not
        | an assistant, or an empty scope — every course, as before); the method
        | never answers `[]`.
        */
        $contextId = app(WorkspaceContext::class)->id();
        $scoped = $contextId === null
            ? null
            : $assistants->scopedCourseIdsFor($user, $contextId);

        // Spec 043: the owner (or a co-owner) filters by teacher — a user uuid,
        // or `none` for «بلا مدرس». Everybody else's list is already theirs.
        $teacher = $request->string('teacher')->toString();
        $teacher = $teacher !== '' && $contextId !== null && $assistants->actsForWholeAcademy($user, $contextId)
            ? $teacher
            : null;

        // Whoever is not staff here reads a private course only when enrolled in
        // it, as `CoursePolicy::view()` answers (owner decision 2026-12-23).
        // `null` is «staff»: no such limit.
        $enrolled = ! $publishedOnly || ($contextId !== null && $user->workspaces()
            ->wherePivot('role', '!=', Roles::STUDENT)
            ->where('workspaces.id', $contextId)
            ->exists())
            ? null
            : app(EnrollmentDirectory::class)->activeCourseIdsFor($user);

        return [$publishedOnly, $scoped, $teacher, $enrolled];
    }

    /**
     * The database half of the course list (the Scout search is `index()`'s
     * alone).
     *
     * @param  list<int>|null  $scoped
     * @param  list<int>|null  $enrolled
     * @return Builder<Course>
     */
    private function listQuery(bool $publishedOnly, ?array $scoped, string $searchTerm, ?string $teacher, ?array $enrolled): Builder
    {
        return Course::query()
            ->when($teacher === 'none', fn ($query) => $query->whereNull('teacher_user_id'))
            ->when($teacher !== null && $teacher !== 'none', fn ($query) => $query->whereIn(
                'teacher_user_id',
                User::query()->where('uuid', $teacher)->select('id'),
            ))
            ->when($publishedOnly, fn ($query) => $query
                ->where('status', 'published')
                ->when($enrolled !== null, fn ($open) => $open->where(fn ($own) => $own
                    ->where('visibility', CourseVisibility::Public->value)
                    ->orWhereIn('id', $enrolled ?? []))))
            ->when($scoped !== null, fn ($query) => $query->whereIn('id', $scoped ?? []))
            ->when(
                $searchTerm !== '',
                fn ($query) => $query->where('title', 'like', '%'.$searchTerm.'%'),
            )
            ->orderByDesc('created_at');
    }

    /**
     * The course, with its PUBLISHED outline.
     *
     * The eager load used to be a bare `sections.chapters.lessons`, which handed
     * every enrolled student every draft in the course — titles and all — from
     * the one endpoint the detail page calls. The authoring tree that shows
     * drafts is `/courses/{course}/tree`, and it is 403 to anyone without
     * `LESSONS_MANAGE`.
     *
     * Filtered here rather than by a flag on the caller: only one endpoint in
     * this module returns drafts, and it is the one whose name says so.
     * `DraftExposureTest` greps the whole response body for a sentinel title.
     */
    public function show(Request $request, Course $course): JsonResponse
    {
        $this->authorize('view', $course);

        $resource = CourseResource::make($course->loadExists('classSessions')->load([
            'subject',
            'sections' => fn ($query) => $query->published()->orderBy('order'),
            'sections.chapters' => fn ($query) => $query->published()->orderBy('order'),
            'sections.chapters.lessons' => fn ($query) => $query->select(Lesson::LIST_COLUMNS)->visibleToStudents()->orderBy('order'),
        ]));

        LessonAudience::pruneOutline($this->currentUser($request), $course->sections);

        return response()->json($this->withReach($request, $course, $resource));
    }

    /**
     * The subjects a course may be filed under.
     *
     * ⚠️ AN AUTHENTICATED ROUTE RATHER THAN THE PUBLIC ONE. `/marketplace/subjects`
     * exists but answers `slug`, `name`, `icon` and a teacher count — a
     * visitor's payload, guarded by `PublicFieldAllowlist`, with no uuid in it.
     * Adding one there to save a route would widen a public payload for the
     * convenience of an authoring form.
     *
     * No permission beyond being signed in: it is platform reference data that
     * every teacher needs before they can create anything, and it names nobody.
     */
    public function subjects(): JsonResponse
    {
        return response()->json([
            'data' => Subject::query()
                // A translatable column is JSON, so the sort names the locale's
                // key: ordering the raw document sorts by `{"ar":"…` and is right
                // only for as long as every row carries exactly one language.
                ->orderBy('name->'.app()->getLocale())
                ->get(['uuid', 'name'])
                ->map(fn (Subject $subject): array => [
                    'uuid' => (string) $subject->uuid,
                    'label' => (string) $subject->name,
                ])
                ->all(),
        ]);
    }

    public function store(CreateCourseRequest $request, CreateCourse $action): JsonResponse
    {
        $course = $action->handle(CreateCourseDTO::fromArray($request->validated()), $this->currentUser($request));

        return response()->json(CourseResource::make($course), 201);
    }

    public function update(UpdateCourseRequest $request, Course $course): JsonResponse
    {
        $this->authorize('update', $course);

        $data = $request->validated();

        /*
        | ⛔ ظهورُ الكورسِ قرارُ مدرّسِه وحدَه (قرارُ المالك 2026-09-26). المساعدُ
        | يحملُ `courses.update` ويبقى يُعدِّلُ كلَّ شيءٍ آخر؛ هذا الحقلُ وحدَه
        | يُسأَلُ عنه `changeVisibility`. ويُسأَلُ عن **التغيير** لا عن ذِكرِ
        | المفتاح: عميلٌ يُعيدُ القيمةَ الحاليّةَ مع عنوانٍ جديدٍ لا يُرفَض.
        */
        if (array_key_exists('visibility', $data) && $data['visibility'] !== $course->visibility) {
            $this->authorize('changeVisibility', $course);
        }

        /*
        | ⛔ والسعرُ كذلك (قرارُ المالك 2026-09-30): `is_free_enrollment` و
        | `price_minor` و`currency` يُسأَلُ عنها `changePricing` — وعن **التغيير**
        | لا عن ذِكرِ المفتاح، فشاشةُ التعديلِ تُعيدُ العملةَ وعلامةَ «مجاني» في
        | كلِّ حفظ.
        */
        if (self::changesPricing($data, $course)) {
            $this->authorize('changePricing', $course);
        }

        /*
        | ⚠️ THE UUID BECOMES AN ID BEFORE THE UPDATE, and `subject` never reaches
        | `update()`. It is not a column — a mass assignment carrying it would be
        | discarded in silence, which is precisely how `subject_id` came to be
        | NULL on every course on the platform: fillable since 007 and written by
        | nobody.
        */
        if (array_key_exists('subject', $data)) {
            $data['subject_id'] = SubjectResolver::id($data['subject']);
        }

        unset($data['subject']);

        /*
        | ⚠️ THE PROMO LINK GOES THROUGH ITS ACTION, NOT THROUGH `update()`
        | (018 · FR-009). `promo_video_url` is not a column, and writing the id
        | by mass assignment would skip the marketplace condition AND leave the
        | previous approval standing over a new video — which is the whole point
        | of doing it in one statement inside the action.
        */
        $promoUrl = $data['promo_video_url'] ?? null;
        $hasPromoKey = array_key_exists('promo_video_url', $data);
        unset($data['promo_video_url']);

        /*
        | ⚠️ ONE TRANSACTION, AND THE REASON IS THE REFUSAL BELOW IT.
        | `SetCoursePromoVideo` throws for a teacher who is not publicly listed
        | (FR-009) — and that check cannot move above the update, because the
        | promo write has to happen after it. Left unwrapped, a refused video
        | answers 422 while the title and price the same request carried are
        | already committed: the client is told nothing happened, and something
        | did.
        */
        DB::transaction(function () use ($course, $data, $hasPromoKey, $promoUrl): void {
            $course->update($data);

            if ($hasPromoKey) {
                app(SetCoursePromoVideo::class)->handle($course, is_string($promoUrl) ? $promoUrl : null);
            }
        });

        return response()->json(CourseResource::make($course->fresh()));
    }

    /**
     * Whether this write MOVES any of the three pricing keys. A key echoed back
     * with its current value is not a change.
     *
     * @param  array<string, mixed>  $data
     */
    private static function changesPricing(array $data, Course $course): bool
    {
        // The teacher's approved rate is looked up by these two, so moving either one
        // moves what a student pays and what the teacher earns (2026-12-24).
        if ((array_key_exists('subject', $data) && $data['subject'] !== $course->subject?->uuid)
            || (array_key_exists('grade_level', $data) && ($data['grade_level'] ?: null) !== ($course->grade_level ?: null))) {
            return true;
        }

        if (array_key_exists('is_free_enrollment', $data)
            && (bool) $data['is_free_enrollment'] !== (bool) $course->is_free_enrollment) {
            return true;
        }

        if (array_key_exists('price_minor', $data)) {
            $sent = $data['price_minor'];
            $held = $course->getAttribute('price_minor');

            if (($sent === null) !== ($held === null) || ($sent !== null && (int) $sent !== (int) $held)) {
                return true;
            }
        }

        return array_key_exists('currency', $data)
            && $data['currency'] !== null
            && $data['currency'] !== $course->currency;
    }

    /**
     * The platform decides whether a promo video may play publicly (018 · FR-006).
     *
     * No `authorize()` here: the permission is PLATFORM-level and the action
     * asks for it directly. A policy on `Course` would be answered inside the
     * teacher's workspace, which is the wrong question entirely — and
     * `Gate::before` waves a super admin past a policy anyway.
     */
    public function reviewPromoVideo(ReviewPromoVideoRequest $request, string $courseUuid, ReviewCoursePromoVideo $action): JsonResponse
    {
        $reviewed = $action->handle(
            $this->currentUser($request),
            $courseUuid,
            (string) $request->validated('decision'),
            $request->validated('reason'),
        );

        return response()->json(CourseResource::make($reviewed));
    }

    public function publish(Request $request, Course $course, PublishCourse $action): JsonResponse
    {
        $this->authorize('publish', $course);

        $published = $action->handle($course);

        return response()->json($this->withReach($request, $published, CourseResource::make($published)));
    }

    /**
     * Back to draft — the undo the teacher's screen never had (2026-09-26).
     *
     * `ChangeCourseStatus` has carried the `Draft` branch (and its activity-log
     * row) since the panel stopped writing the column raw; only the route was
     * missing, so a teacher who published by mistake could not take it back
     * without an officer. Same permission as publishing: it is the same switch.
     */
    public function unpublish(Request $request, Course $course, ChangeCourseStatus $action): JsonResponse
    {
        $this->authorize('publish', $course);

        $draft = $action->handle($course, CourseStatus::Draft);

        return response()->json($this->withReach($request, $draft, CourseResource::make($draft)));
    }

    /**
     * Stamp «why is this not public» for a reader who may edit the course.
     *
     * ⚠️ THE PROFILE IS READ WITHOUT THE WORKSPACE SCOPE — `teacher_profiles` is
     * tenant-owned, and `ReadPublicCourse` documents what the scoped eager load
     * answers: null, so an approved teacher would read as «not listed».
     */
    private function withReach(Request $request, Course $course, CourseResource $resource): CourseResource
    {
        if ($request->user()?->can('update', $course) !== true) {
            return $resource;
        }

        $course->loadMissing([
            'workspace',
            'creator',
            'creator.teacherProfile' => fn ($query) => $query->withoutWorkspaceScope(),
            // The course's TEACHER, which the blockers now judge (2026-09-30).
            'teacherProfile',
        ]);

        $reader = $this->currentUser($request);

        return $resource
            ->withPublicListingBlockers($course->publicListingBlockers())
            ->withVisibilityControl($reader->can('changeVisibility', $course))
            ->withPricingControl($reader->can('changePricing', $course))
            ->withTrialControl($reader->can('chooseTrialLesson', $course));
    }

    public function destroy(Course $course): JsonResponse
    {
        $this->authorize('delete', $course);

        $course->delete();

        return response()->json(null, 204);
    }
}
