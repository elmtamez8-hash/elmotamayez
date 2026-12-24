<?php

declare(strict_types=1);

namespace App\Modules\Learning\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Courses\Enums\LessonType;
use App\Modules\Courses\Models\Course;
use App\Modules\Courses\Models\Lesson;
use App\Modules\Courses\Support\LessonAudience;
use App\Modules\Courses\Support\LessonTypeRegistry;
use App\Modules\Courses\Support\MarkdownRenderer;
use App\Modules\Courses\Support\ReferenceSummary;
use App\Modules\Learning\Actions\EnrollStudent;
use App\Modules\Learning\Actions\MarkLessonComplete;
use App\Modules\Learning\Actions\ReadCourseAnnouncements;
use App\Modules\Learning\Actions\ReadCurriculum;
use App\Modules\Learning\Actions\ResetProgress;
use App\Modules\Learning\Enums\EnrollmentStatus;
use App\Modules\Learning\Http\Resources\CourseAnnouncementResource;
use App\Modules\Learning\Http\Resources\CurriculumResource;
use App\Modules\Learning\Http\Resources\EnrollmentResource;
use App\Modules\Learning\Models\Enrollment;
use App\Modules\Learning\Models\LessonProgress;
use App\Modules\Learning\Support\LessonAccess;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Tenancy\Support\Roles;
use App\Shared\Contracts\AssistantScopeDirectory;
use App\Shared\Contracts\CohortDirectory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class EnrollmentController extends Controller
{
    /**
     * Everything this person is enrolled in, newest first.
     *
     * ⚠️ `status` IS VALIDATED, NEVER SILENTLY DROPPED. A filter that vanishes on
     * an unrecognised value hands the reader EVERY enrolment under the heading
     * «كورساتٌ جارية» — a wrong number that looks right, which is worse than a
     * refusal. Same line `CertificateController@index` draws for its `course`
     * filter, and the reason 029's count card can ask for one status at a time
     * instead of counting the rows of a fifteen-row page.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['sometimes', Rule::enum(EnrollmentStatus::class)],
            /*
            | «Am I enrolled in THIS course?» — asked by the public course page
            | before it reads the curriculum and the groups (2026-09-26). Both of
            | those refuse a reader with no enrolment, so a signed-in student
            | browsing a course they had not bought fired two 403s on every visit.
            | This is the question those two answer by refusing, asked of the
            | reader's own rows instead: a 200 with zero or one entries.
            */
            'course' => ['sometimes', 'uuid'],
            /*
            | A count card asks for ONE row and reads `meta.total` (the student
            | dashboard's «مكتملة» and its «am I new?» check), so a page of fifteen
            | enrolments with their courses, teachers and workspaces is not built
            | to be thrown away. Fifteen stays the ceiling, never raised by a caller.
            */
            'per_page' => ['sometimes', 'integer', 'between:1,15'],
        ]);

        // بلا نطاقٍ: قائمةُ «تعلّمي» هي صفوفُ الطالبِ نفسِه عندَ كلِّ مدرّسيه،
        // والنطاقُ يحذفُ منها كلَّ مدرّسٍ غيرِ الذي خُتِمَ عليه العمود.
        $enrollments = Enrollment::query()
            ->withoutWorkspaceScope()
            ->where('student_user_id', $this->currentUser($request)->getKey())
            ->when(
                $validated['status'] ?? null,
                fn ($query, string $status) => $query->where('status', $status),
            )
            // Through the relation, which carries the scope bypass and
            // `withTrashed()` — a course from another teacher is still found.
            ->when(
                $validated['course'] ?? null,
                fn ($query, string $course) => $query->whereHas('course', fn ($courses) => $courses->where('uuid', $course)),
            )
            /*
            | ⛔ `enrollments.course_id` HAS NO FOREIGN KEY, and until courses were
            | soft-deleted a deleted course left its enrolments pointing at no row
            | at all — `EnrollmentResource` then read `->uuid` on null and this
            | whole list answered 500 for every buyer of that one course. Those
            | rows still exist on a live database, so they are left out here
            | rather than taking everyone's list down. A SOFT-deleted course still
            | resolves (`Enrollment::course()` carries `withTrashed()`), so a buyer
            | keeps seeing what they bought.
            */
            ->whereHas('course')
            // The workspace comes with it: `EnrollmentResource` names the teacher
            // so a student can open the one private conversation with them, and a
            // Resource runs once per row — a query inside it is an N+1 by
            // construction.
            // The course's TEACHER names «راسِل …» (2026-09-28) — its profile's
            // person, `creator` only for a course with none (2026-09-30).
            ->with(['course.creator', 'course.teacherProfile.user', 'workspace'])
            ->orderByDesc('enrolled_at')
            ->paginate((int) ($validated['per_page'] ?? 15));

        /*
        | ⚠️ `->response()->getData(true)`, NEVER `response()->json(Resource::collection(…))`.
        | The second form never calls `toResponse()`, so `links` and `meta` are
        | dropped in SILENCE — and this endpoint shipped that way, which means the
        | body was a BARE ARRAY. All four readers under `frontend/src` read
        | `res.data ?? []`, so every one of them saw `undefined` and rendered
        | ZERO ROWS for every student on the platform: «تعلّمي» empty for people
        | who had paid, the course picker in credit purchase empty, the points
        | store unable to name a teacher, and two dashboard counters at nought.
        |
        | ⚠️ AND THE SHAPE CHANGES: a bare array becomes `{data, links, meta}`.
        | What was checked before changing it, and found: FOUR list readers under
        | `frontend/src` (`enrollments`, `billing/purchase`, `store`, the
        | dashboard), every one already reading `res.data` — which is what the
        | wrapper restores; ZERO tests touching this index at all; and nothing
        | anywhere indexing the top level. So what is ADDED is `meta` and nothing
        | breaks. The zero is the reason it survived this long.
        */
        // «Who teaches it» for the page at once — `EnrollmentResource` names them.
        Course::primeCreatorTeaches(collect($enrollments->items())->map->course->filter());

        return response()->json(EnrollmentResource::collection($enrollments)->response()->getData(true));
    }

    /**
     * Self-enrolment, and it is FREE COURSES ONLY (027 · FR-004).
     *
     * ⚠️ UNTIL SPEC 027 THIS GRANTED ANY AUTHENTICATED ACCOUNT ACTIVE ACCESS TO
     * ANY PUBLISHED COURSE ON THE PLATFORM, FREE. `CoursePolicy::view()` allows
     * every published course, and `belongsToCurrentWorkspace()` raises no
     * objection on a null context — which is every student, since a student is a
     * member of no workspace. `EnrollStudent` then writes `status = active`
     * directly. Register an account, harvest a uuid from the public marketplace,
     * POST here: curriculum, lessons and playback grants all open. It shipped
     * with zero callers under `frontend/src`, which is why nobody noticed.
     *
     * ⛔ AND THE PREDICATE IS `Course::isFree()` — the teacher's explicit
     * «كورس مجاني» flag (owner decision 2026-09-25). It used to be inferred
     * («price 0 and no sellable plan»), which opened every new course for free
     * once the price left the form: a course is sold through plans only, and a
     * course born at price 0 with no plan yet is a course nobody has decided to
     * give away.
     *
     * The route is not deleted: a genuinely free course is a real case, and it is
     * the only one that still passes.
     */
    public function enroll(
        Request $request,
        string $courseUuid,
        EnrollStudent $action,
        CohortDirectory $cohorts,
    ): JsonResponse {
        $course = $this->courseByUuid($courseUuid);

        $this->authorize('view', $course);

        if (! $course->isPublished()) {
            return response()->json(['message' => 'Course is not available for enrollment.'], 422);
        }

        return $this->enrolFree($course, $this->currentUser($request), $action, $cohorts);
    }

    /** What a join link opens, for a reader who may have no account yet. */
    public function invite(string $token): JsonResponse
    {
        $course = $this->courseByJoinToken($token);

        return response()->json(['data' => [
            'title' => $course->title,
            'teacher_name' => $course->teacherUser()?->name,
        ]]);
    }

    /**
     * Joining through the teacher's link (owner decision 2026-12-24) — the way
     * into a free PRIVATE course, which `enroll()` refuses to everybody outside it.
     *
     * ⛔ THE TOKEN STANDS IN FOR `CoursePolicy::view()` AND FOR NOTHING ELSE: the
     * course must still be published and free, and the teaching-account and
     * full-course refusals are the ones `enroll()` asks.
     */
    public function join(
        Request $request,
        string $token,
        EnrollStudent $action,
        CohortDirectory $cohorts,
    ): JsonResponse {
        $course = $this->courseByJoinToken($token);
        $enrollment = $this->enrolmentIn($request, $course);

        // Pressing the link again is not a refusal, even once the course is full.
        if ($enrollment?->grantsContentAccess() === true) {
            return response()->json(EnrollmentResource::make($enrollment));
        }

        /*
        | ⛔ A FREE ENROLMENT THE PLATFORM CLOSED IS NOT REOPENED BY A LINK the
        | student still holds — `EnrollStudent::handOver()` would make it active
        | again. A lapsed subscription or purchase is another matter: the course
        | is free now and they may come in like anybody else.
        */
        if ($enrollment !== null && $enrollment->source === 'manual') {
            return response()->json(['message' => 'أُغلِق تسجيلك في هذا الكورس. تواصل مع المدرّس.'], 422);
        }

        return $this->enrolFree($course, $this->currentUser($request), $action, $cohorts);
    }

    /** The course a live join link opens, or 404 — published and free, asked now. */
    private function courseByJoinToken(string $token): Course
    {
        $course = Course::query()->withoutWorkspaceScope()->where('join_token', $token)->firstOrFail();

        abort_unless($course->isPublished() && $course->isFree(), 404);

        return $course;
    }

    /** The refusals and the write both free doors share. */
    private function enrolFree(Course $course, User $student, EnrollStudent $action, CohortDirectory $cohorts): JsonResponse
    {
        /*
        | ⛔ A TEACHER NEVER ENROLS — IN ANY COURSE, THEIRS INCLUDED.
        |
        | Reported 2026-09-08 against a live page: `CoursePolicy::view()` allows
        | every PUBLISHED course to every reader, so the owner walked straight
        | through their own door and wrote a real `enrollments` row — counted in
        | `enrolled_count`, listed in their own «تعلّمي», and on the paid
        | door an order they would then approve themselves.
        |
        | ⚠️ THREE DOORS, ONE PREDICATE. This is the free one; the paid course sits
        | in `OrderController::store()` and the subscription in
        | `PurchaseSubscription`. Refused HERE rather than inside `EnrollStudent`
        | — see the note there: that Action is the FULFILMENT path, and a refusal
        | at fulfilment strands a paid order in `failed_jobs` instead of stopping
        | a purchase.
        */
        if ($student->teachesOnPlatform()) {
            return response()->json(['message' => 'هذا الحسابُ حسابُ مدرّسٍ على المنصّة، والمدرّسُ لا يشتركُ في الكورسات.'], 422);
        }

        /*
        | ⚠️ **034 . FR-023 — THE SECOND DOOR, AND WITHOUT IT THE GUARD COVERS
        | HALF THE PRODUCT.** A FREE course never passes through `CreateOrder` at
        | all, so a full free course would keep accepting enrolments without
        | limit — a room with thirty chairs and no ceiling on who walks in. Same
        | predicate, read from the same place: the two conditions live behind
        | `courseIsFull()` because a one-line version of this refuses every
        | recorded course on the platform.
        */
        if ($cohorts->courseIsFull((int) $course->getKey())) {
            return response()->json([
                'message' => 'اكتملت مجموعات هذا الكورس. سجِّل في الدَّور ونُعلِمك حين يُفتح مكان.',
                'code' => 'course_full',
            ], 422);
        }

        // ⛔ The teacher's explicit flag, and nothing else (owner decision
        // 2026-09-25): an unflagged course is never enrolled in for free,
        // whether or not a plan is on sale yet.
        if (! $course->isFree()) {
            return response()->json([
                'message' => 'هذا الكورس يُشترَك فيه بطلبٍ معتمَد.',
                'code' => 'purchase_required',
            ], 422);
        }

        $enrollment = $action->handle($course, $student);

        return response()->json(EnrollmentResource::make($enrollment), 201);
    }

    /**
     * The whole course as a curriculum: every item with its state, and a reason
     * on every closed one (`US1` · FR-008 · FR-009).
     *
     * ⚠️ THE ENROLMENT LOOKUP IS THE ENTIRE GUARD, and it has to be explicit.
     * `{course}` is resolved by implicit binding, and `WorkspaceScope` adds no
     * condition at all when the context is null — which it always is for a
     * student, who is a member of no workspace and whose `last_workspace_id` is
     * never written by anything on their path. So the binding resolves ANY
     * teacher's course by uuid, and only owning a row in `enrollments` for it
     * stands between a stranger and this payload.
     *
     * `403`, not `404`: the reader is authenticated and the course is one they
     * could buy — pretending it does not exist would break the buy button beside
     * the message.
     */
    public function curriculum(Request $request, string $courseUuid, ReadCurriculum $action): JsonResponse
    {
        $course = $this->courseByUuid($courseUuid);

        $enrollment = $this->enrolmentIn($request, $course);

        if ($enrollment === null) {
            return $this->notEnrolled();
        }

        $this->authorize('view', $enrollment);

        return response()->json(CurriculumResource::make($action->handle($enrollment)));
    }

    /**
     * What was said about this course, for the student it was said to (US2 ·
     * FR-019).
     *
     * The same enrolment guard as {@see curriculum()} and for the same reason: a
     * student has no workspace context, so the implicit `{course}` binding
     * resolves any teacher's course by uuid and nothing but a row in
     * `enrollments` stands in front of this payload.
     */
    public function announcements(Request $request, string $courseUuid, ReadCourseAnnouncements $action): JsonResponse
    {
        $course = $this->courseByUuid($courseUuid);

        $enrollment = $this->enrolmentIn($request, $course);

        if ($enrollment === null) {
            return $this->notEnrolled();
        }

        $this->authorize('view', $enrollment);

        return response()->json([
            'data' => CourseAnnouncementResource::collection($action->handle($course)),
        ]);
    }

    /**
     * The reader's own enrolment in this course, or null.
     *
     * ⚠️ ONE SPELLING FOR EVERY DOOR ONTO THE COURSE PAGE. Two endpoints asking
     * «is this course theirs» in two ways is the defect this repository keeps
     * paying for — one answer on the screen and another behind the button.
     */
    private function enrolmentIn(Request $request, Course $course): ?Enrollment
    {
        /*
        | ⛔ **بلا نطاقٍ: المُرشِّحُ هنا هو المِلكيّةُ، لا المساحة.**
        | `WorkspaceScope` يقرِنُ `users.last_workspace_id` — وهو مختومٌ لكلِّ
        | طالبٍ أُضيفَ يوماً إلى مساحةِ عمل — فيُخفي عن الطالبِ تسجيلَه هو عندَ
        | مدرِّسٍ آخر، ويُجابُ «لستَ مسجَّلاً» عن كورسٍ دفعَ ثمنَه.
        */
        return Enrollment::query()
            ->withoutWorkspaceScope()
            ->where('course_id', $course->getKey())
            ->where('student_user_id', $this->currentUser($request)->getKey())
            ->first();
    }

    /**
     * `403`, not `404`: the reader is authenticated and the course is one they
     * could buy — pretending it does not exist would break the buy button beside
     * the message.
     */
    private function notEnrolled(): JsonResponse
    {
        return response()->json([
            'message' => 'لا تملك تسجيلاً في هذا الكورس.',
            'code' => LessonAccess::NOT_ENROLLED,
        ], 403);
    }

    public function showLesson(Request $request, string $enrollmentUuid, string $lessonUuid): JsonResponse
    {
        $enrollment = $this->enrollmentByUuid($enrollmentUuid);
        $lesson = $this->lessonByUuid($lessonUuid);

        $this->authorize('view', $enrollment);

        // `completeLesson` below has always checked this and this method never
        // did — so any lesson uuid could be read through an enrolment of one's
        // own, and `canAccessLesson` answers about sequence, not about which
        // course the lesson is in.
        if ($lesson->course_id !== $enrollment->course_id) {
            return response()->json(['message' => 'This lesson does not belong to the enrolled course.'], 404);
        }

        return response()->json($this->lessonPayload($lesson, $enrollment->accessTo($lesson), $enrollment));
    }

    /**
     * The same lesson, without making the client carry an enrolment uuid.
     *
     * `/learn/{lesson}` is reached from a course page that knows the COURSE
     * uuid, not the enrolment's, so every caller was either doing a second
     * lookup to turn one into the other or — as the student player did — not
     * calling this at all and rendering video and nothing else.
     *
     * The server has the viewer and the lesson, which is everything needed to
     * find the enrolment. A 404 when there is none: that a particular lesson
     * exists is itself information.
     */
    public function showLessonForViewer(Request $request, string $lessonUuid): JsonResponse
    {
        $lesson = $this->lessonByUuid($lessonUuid);

        $viewer = $this->currentUser($request);

        /*
        | ⛔ **مالكُ المنصّةِ يفتح، والبابانِ يتحرّكانِ معاً.**
        |
        | `Gate::before` يُمرِّرُ `users.is_super_admin` فوقَ كلِّ سياسةٍ في
        | المنتَج — وهذانِ البابانِ يسألانِ العضويّةَ مباشرةً لا سياسةً، فكانا
        | الاستثناءَ الوحيد: المالكُ يفتحُ أيَّ شاشةٍ في المنصّةِ ويُردُّ عن
        | صفحةِ الدرسِ وحدَها بـ«لا تملك تسجيلاً في هذا الكورس».
        |
        | ⚠️ **ويُقرَأُ هنا وفي `IssuePlaybackGrant::mayWatch()` معاً**، وإلّا
        | انفتحتِ الصفحةُ ورفضَ الفيديو — وهو بعينِه عطبُ ٠١٨: `mayWatch()` يقولُ
        | نعم والتسلسلُ يقولُ لا، فصارَ تسجيلٌ مدفوعٌ غيرَ قابلٍ للفتحِ إطلاقاً.
        |
        | ⚠️ **وسقفٌ مكتوبٌ لا مخبوء**: `LessonAudience` لا يعرفُ هذا الاستثناءَ،
        | فشجرةُ المنهجِ قد تُسقِطُ عن المالكِ صفّاً مقصوراً على مجموعة. البابُ
        | المقصودُ مفتوحٌ، والقائمةُ لم تُوسَّعْ — قرارُ المالكِ ٢٠٢٦-٠٩-١٦.
        */
        if ($viewer->isSuperAdmin()) {
            return response()->json($this->lessonPayload($lesson, LessonAccess::allow()));
        }

        // بلا نطاقٍ، للسببِ المكتوبِ فوقَ `enrolmentIn()`: المِلكيّةُ هي المُرشِّح.
        $enrollment = Enrollment::query()
            ->withoutWorkspaceScope()
            ->where('course_id', $lesson->course_id)
            ->where('student_user_id', $viewer->getKey())
            ->first();

        if ($enrollment !== null) {
            $this->authorize('view', $enrollment);

            // The enrolment was found BY this viewer's id, so its student is the
            // viewer — the gate need not fetch the same row again.
            $enrollment->setRelation('student', $viewer);

            return response()->json($this->lessonPayload($lesson, $enrollment->accessTo($lesson), $enrollment));
        }

        /*
         * ⚠️ THE AUTHOR'S SIDE, AND WITHOUT IT THE TEACHER HAS NO PLAYER AT ALL.
         *
         * This is the only surface in the product that plays a lesson, and it
         * required an enrolment — which no teacher holds in their own workspace.
         * So the recording button on the teacher's own session page, the single
         * link to a published recording, answered «العنصر المطلوب غير موجود أو
         * حُذف» about a video they had just taught. `IssuePlaybackGrant::mayWatch`
         * had allowed them all along; the entitlement existed and the door did
         * not.
         *
         * Membership of the lesson's workspace is the same predicate that Action
         * uses for the author's branch, spelled here rather than called across
         * the module boundary (Constitution III). It is not a widening of the
         * student route: a student is not a workspace member — the only writers
         * of that pivot are `AcceptInvitation` and `CreateWorkspace`, so
         * enrolling never grants it.
         */
        /*
         | ⛔ **AND THE PREDICATE IS THE PIVOT ROLE, NEVER MERE MEMBERSHIP.**
         | Measured on a real database on 2026-09-09: `workspace_members` holds
         | **six rows with role `student`** — a teacher, an invitation or a
         | seeder puts a student into a workspace — so «member ⇒ author» hands
         | those six the DRAFT tree of that workspace, past every status check
         | below. Asked in the negative, as `User::teachesOnPlatform()` does, so
         | an unknown custom role falls toward refusal rather than toward the
         | open door. `IssuePlaybackGrant::mayWatch()` asks it the same way, and
         | the two must move together: one widened alone opens the page and
         | refuses the video, or the reverse.
         */
        /*
         | ⛔ **AND A CONFINED ASSISTANT IS THE AUTHOR OF THEIR OWN COURSES ONLY.**
         | The pivot role answers «staff of this workspace», not «staff of this
         | course», so an assistant confined to one course opened the DRAFT
         | lessons of every other course here by uuid — while `CoursePolicy`
         | refused them that course's own page. Outside the scope they fall
         | through to the student's route below, exactly as a stranger does.
         | `IssuePlaybackGrant::mayWatch()` asks the same, or the page and the
         | video disagree.
         */
        if ($viewer->workspaces()
            ->wherePivot('role', '!=', Roles::STUDENT)
            ->where('workspaces.id', $lesson->workspace_id)
            ->exists()
            && app(AssistantScopeDirectory::class)->mayActOnCourse(
                $viewer,
                (int) $lesson->workspace_id,
                (int) $lesson->course_id,
            )) {
            return response()->json($this->lessonPayload($lesson, LessonAccess::allow()));
        }

        /*
        | ⛔ **الدرسُ المفتوحُ لكلِّ حسابٍ مسجَّلِ الدخول** (قرارُ المالكِ
        | ٢٠٢٦-٠٩-٢٤). كانت الصفحةُ العامّةُ تكتبُ «مفتوح مجّاناً» على الدرسِ ولا
        | طريقَ إليه: هذا البابُ يطلبُ تسجيلاً، و`IssuePlaybackGrant::mayWatch()`
        | يمنحُ الفيديو نفسَه لأيِّ حسابٍ منذ ٠٣٢ — فالفيديو مسموحٌ والصفحةُ التي
        | تُشغِّلُه مغلقة، وهو «بابانِ يختلفان» بالأدوارِ معكوسة.
        |
        | ⚠️ **وبما يسألُه `mayWatch()` بالضبط، سؤالاً سؤالاً**: التسجيلُ الصفّيُّ
        | خارجٌ (يُفتَحُ بالمقعدِ لا بالوسم، وهناك يعودُ قبلَ سؤالِ الفتح) · ثمّ
        | `LessonAudience` · ثمّ السلسلةُ منشورة · ثمّ `isOpen()`. والأخيرُ لا
        | `is_free` وحدَه: الوسمانِ سؤالٌ واحدٌ منذ ٢٠٢٦-٠٩-٠٩، و`LessonGate`
        | و`mayWatch()` و`free_with_account` كلُّها تقرؤه، فقراءةُ نصفِه هنا
        | تهجئةٌ ثانية.
        |
        | ⚠️ **ولا تسجيلَ خلفَه**: `enrollment_uuid` فارغ، فالصفحةُ لا ترسمُ ضابطَ
        | الإتمام، وبابُ الإتمامِ يطلبُ معرّفَ تسجيلٍ لا وجودَ له — فلا يُحسَبُ هذا
        | الدرسُ في تقدّمِ أحدٍ ولا يُنشئُ تسجيلاً.
        */
        if ($lesson->class_session_id === null
            && LessonAudience::hiddenFor($viewer, $lesson) === null
            && $lesson->isVisibleChain()
            && $lesson->isOpen()
            && $lesson->courseIsLive()) {
            return response()->json($this->lessonPayload($lesson, LessonAccess::allow()));
        }

        /*
        | ⚠️ **والرمزُ هو ما يصلُ إلى الشاشة، لا الجملة.** `userMessage()` يطرحُ
        | نصَّ كلِّ ٤٠٤ ويطبعُ «العنصر المطلوب غير موجود أو حُذف» — وهو حارسٌ
        | صحيحٌ (٤٠٤ الإطاريُّ إنجليزيٌّ ولا يصلحُ لشاشة) بثمنٍ خاطئ: قيلَ للمالكِ
        | إنَّ المحتوى **حُذِف** بينما هو موجودٌ ولا يخصُّه. و`BY_CODE` هي آليّةُ
        | ذلكَ الملفِّ نفسِها: رمزٌ يُوثَقُ به، لا نصٌّ يُمرَّر.
        */
        return response()->json([
            'message' => 'لا تملك تسجيلاً في هذا الكورس.',
            'code' => 'not_enrolled',
        ], 404);
    }

    /**
     * What a student may see of one item.
     *
     * Shared by both entrances so the two cannot drift — the moment they do, one
     * of them is showing a field the other decided to withhold.
     *
     * @return array<string, mixed>
     */
    private function lessonPayload(Lesson $lesson, LessonAccess $access, ?Enrollment $enrollment = null): array
    {
        // `course:id,uuid` joins the existing eager load rather than adding a
        // query: the break-report door is addressed by (course, lesson), and a
        // lazy `$lesson->course` here would be one more SELECT on the one
        // endpoint that plays every lesson in the product.
        //
        // ⚠️ AND EVERY TENANT RELATION CARRIES THE BYPASS. A reader stamped on
        // another teacher's workspace (`users.last_workspace_id`) resolves a
        // context the scope then ANDs onto these reads: `course` came back null,
        // so `course_uuid` was null and the page lost its curriculum rail and
        // its break-report button — measured on the free-lesson door
        // (`LessonFreeForAnyAccountTest`), and true of an enrolled stamped
        // student before it. `attachments` is unscoped at the relation already.
        //
        // `loadMissing` for section and chapter: the gate's `isVisibleChain()`
        // has already fetched both WITH the bypass on every path that reaches
        // here through an enrolment, so `load` read them a second time. Any copy
        // already loaded is that unscoped one; on the branches that never asked
        // the gate they are fetched here, unscoped, as before. `attachments` and
        // `course` stay a plain `load` — nothing upstream promises a bypassed
        // copy of those.
        $lesson->loadMissing([
            'section' => fn ($query) => $query->withoutWorkspaceScope(),
            'chapter' => fn ($query) => $query->withoutWorkspaceScope(),
        ]);
        $lesson->load([
            'attachments',
            'course' => fn ($query) => $query->withoutWorkspaceScope()->select('id', 'uuid'),
        ]);

        // A draft or archived item answers 404, not a payload with a reason.
        //
        // The other refusals — sequence, exam gate — describe an item the student
        // will reach, so naming it is the help FR-043 asks for. An unfinished one
        // is different in kind: FR-025 allows zero draft fields in a student
        // payload, and even the title is a field. That a particular lesson exists
        // at this uuid is itself information about work the teacher has not
        // published.
        // ⛔ ٠٢٦ — **والقائمةُ واحدةٌ معَ `CurriculumResource`.** كلُّ رمزٍ
        // يُسقِطُ الصفَّ من المنهجِ يُجيبُ هنا ـ٤٠٤ للسببِ المكتوبِ فوقَهُ
        // نفسِه: العنوانُ حقلٌ، وإسقاطُ الصفِّ من شاشةٍ واحدةٍ بينما يُرسَلُ
        // عنوانُه من بابٍ آخرَ إخفاءٌ على شاشةٍ واحدةٍ وحسب.
        abort_if(LessonAccess::hidesRow($access->code), 404, 'لا يوجد درس بهذا المعرّف.');

        $canAccess = $access->allowed;
        $type = LessonType::from($lesson->type);

        return [
            'lesson' => [
                'uuid' => $lesson->uuid,
                'title' => $lesson->title,
                'type' => $type->value,
                'type_label' => $type->label(),
                'is_completable' => LessonTypeRegistry::isCompletable($type),
                /*
                | ⚠️ الحقلانِ اللذانِ لم يكنْ لهما قارئ — وبلا الثاني لم يكنْ في
                | المنتَجِ كلِّه ما يُتِمُّ درساً. `POST …/lessons/{lesson}/complete`
                | قائمٌ منذُ ٠١٦، و`enrollment_uuid` أسفلَه يحملُ تعليقاً يقولُ
                | صراحةً إنّه «ما تستعملُه شاشةُ الطالبِ لتعليمِ العنصرِ مكتملاً» —
                | ولا ملفَّ واحدٍ في الواجهةِ ينادي ذلك المسار. فبقيَ «أتممتَ ٠ من
                | ٣ — ٠٪» الحالةَ الوحيدةَ التي يبلغُها طالبٌ في فيديو أو مقال،
                | و`CourseCompleted` لا يُطلَقُ أبداً فلا تصدرُ شهادةٌ إطلاقاً.
                | بلاغُ ٢٠٢٦-٠٩-٠٦.
                |
                | و`may_self_complete` من {@see LessonTypeRegistry} لا محسوبٌ هنا:
                | البابُ أدناه يرفضُ بالقاعدةِ نفسِها، وحقلٌ يُحسَبُ بهجاءٍ وبابٌ
                | يرفضُ بآخرَ هو عطبُ البابَينِ المختلفَين.
                */
                'may_self_complete' => LessonTypeRegistry::isSelfCompletable($type),
                /*
                | Spec 032 · FR-021 — what the break-report button is addressed
                | with.
                |
                | ⚠️ THE ENROLLED STUDENT SEES THE BREAK TOO, and their teacher may
                | not be publicly listed at all — which is exactly why the report
                | door does not ask `publiclyListed()`. Without this field the
                | button could not exist on the one screen that plays every lesson
                | in the product, and «أيُّ قارئ» in FR-017 would mean «any
                | visitor».
                */
                'course_uuid' => $lesson->course?->uuid,
                'is_completed' => $enrollment !== null && LessonProgress::query()
                    ->where('enrollment_id', $enrollment->getKey())
                    ->where('lesson_id', $lesson->getKey())
                    ->where('status', 'completed')
                    ->exists(),
                'content' => $canAccess ? $lesson->content : null,
                // Derived per response, never stored. The student page was
                // rendering the Markdown SOURCE, asterisks and all.
                'content_html' => $canAccess ? MarkdownRenderer::toHtml($lesson->content) : '',
                'external_url' => $canAccess ? $lesson->external_url : null,
                'has_asset' => $canAccess && $lesson->mediaAsset !== null,
                // The exam this item places, or the session it holds a spot for
                // — with the date and the state a `live_session` row needs to
                // say something other than "coming soon" forever (FR-047,
                // FR-048). Not gated on access: knowing that the item ahead is
                // an exam asking for 60% is what tells the student what to do.
                'reference' => ReferenceSummary::for($lesson),
                'exam_gate' => $lesson->exam_gate?->value,
                'exam_gate_label' => $lesson->exam_gate?->label(),
                // FR-019: attachments appear beside the item for the student.
                // Each is opened through its own short-lived grant — there is no
                // permanent path to one, so the list carries a uuid to ask with,
                // never a URL.
                'attachments' => $canAccess ? $lesson->attachments->map(
                    fn (MediaAsset $attachment): array => [
                        'uuid' => $attachment->uuid,
                        'original_filename' => $attachment->original_filename,
                        'kind' => $attachment->kind->value,
                        'kind_label' => $attachment->kind->label(),
                        'is_downloadable' => $attachment->is_downloadable,
                        'is_ready' => $attachment->isPlayable(),
                    ],
                )->values()->all() : [],
            ],
            'can_access' => $canAccess,
            // Why not, in words the student can act on (FR-043). A lock with
            // nothing after it is a support ticket — and an exam gate is
            // invisible from the locked item, since what has to happen is on a
            // different page.
            'blocked_reason' => $access->code,
            'blocked_message' => $access->message,
            'blocked_by_title' => $access->blockedByTitle,
            // Null for the author's view: there is no enrolment behind it, and
            // the field is what a student's screen uses to mark an item complete.
            'enrollment_uuid' => $enrollment?->uuid,
        ];
    }

    public function completeLesson(Request $request, string $enrollmentUuid, string $lessonUuid, MarkLessonComplete $action): JsonResponse
    {
        $enrollment = $this->enrollmentByUuid($enrollmentUuid);
        $lesson = $this->lessonByUuid($lessonUuid);

        $this->authorize('completeLessons', $enrollment);

        if ($lesson->course_id !== $enrollment->course_id) {
            return response()->json(['message' => 'This lesson does not belong to the enrolled course.'], 404);
        }

        /*
        | ⛔ **بلا نطاقٍ، وإلّا أبطلَ هذا السطرُ تجاوزَ `isVisibleChain()` نفسِه.**
        |
        | التحميلُ المُسبَقُ هنا توفيرُ استعلامٍ لا أكثر — لكنّه يكتبُ العلاقتَينِ
        | **تحتَ النطاق**، فترجعانِ `null` لطالبٍ سياقُه مساحةٌ أخرى. و
        | `isVisibleChain()` يستعملُ `loadMissing` بتجاوزٍ مُعلَنٍ في متنِه، فيجدُهما
        | «محمَّلتَينِ» ولا يُعيدُ تحميلَهما — فيُجابُ عن درسٍ **منشورٍ**
        | `not_visible`، ولا يُتِمُّ الطالبُ درساً واحداً عندَ مدرّسٍ آخرَ أبداً.
        |
        | قِيسَ بقيادةِ المسارِ نفسِه: بابُ القراءةِ يمرُّ ٢٠٠ على الدرسِ عينِه
        | لأنّه لا يحملُ هذا السطر. تحميلٌ مُسبَقٌ يُبطِلُ حارساً هو أسوأُ من غيابِه.
        */
        $lesson->load([
            'section' => fn ($query) => $query->withoutWorkspaceScope(),
            'chapter' => fn ($query) => $query->withoutWorkspaceScope(),
        ]);
        $access = $enrollment->accessTo($lesson);

        if (! $access->allowed) {
            // The same sentence the item's own screen shows, rather than the raw
            // English string that used to be here — a refusal that names the
            // previous lesson is one the student can act on, and there is no
            // reason for the two paths to word it differently.
            return response()->json([
                'message' => $access->message,
                'code' => $access->code,
            ], 422);
        }

        /*
         * ⚠️ الرفضُ هنا في المتحكِّمِ لا في الإجراء، وهو خروجٌ مقصودٌ عن قاعدةِ
         * «الحرسُ في الإجراء». الإجراءُ مشتركٌ مع
         * {@see CompleteExamLessonOnSubmission}، وهو الكاتبُ **الشرعيُّ** لعنصرِ
         * الاختبار — فرفضٌ غيرُ مشروطٍ هناك يكسرُ المستمِعَ نفسَه. والقاعدةُ
         * المُطبَّقةُ ليست «هل يُكمَلُ هذا العنصر» بل «أيُّ بابٍ يجوزُ له أن
         * يُعلِنَ الإكمال»، والبابُ هو هذا.
         *
         * ⚠️ وإخفاءُ الزرِّ ليس حرساً: المسارُ كانَ يقبلُ إتمامَ عنصرِ اختبارٍ
         * لأيِّ طالبٍ مسجَّلٍ بطلبٍ واحد — أي تخطّي الاختبارِ وتحريكُ النسبةِ بلا
         * إجابةِ سؤال.
         */
        if (! LessonTypeRegistry::isSelfCompletable(LessonType::from($lesson->type))) {
            return response()->json([
                'message' => 'يكتمل هذا العنصر بتسليم الاختبار نفسه، لا بتعليمه يدويّاً.',
                'code' => 'NOT_SELF_COMPLETABLE',
            ], 422);
        }

        // No `refresh()`: the Action wrote `progress_pct` and `status` through
        // this same instance (`CourseProgress::syncWith()` updates it), so a
        // re-read returned what it already holds — plus its relations again.
        $progress = $action->handle($enrollment, $lesson->getKey());

        return response()->json([
            'status' => $progress->status,
            'course_completed' => $enrollment->isCompleted(),
            'progress_pct' => $enrollment->progress_pct,
        ]);
    }

    /**
     * التراجعُ عن إتمامِ درسٍ واحد.
     *
     * ⚠️ **وفي كورسٍ متسلسلٍ يُقفَلُ ما بعدَه — وذلك ليس أثراً جانبيّاً بل هو
     * القانونُ نفسُه.** `Enrollment::accessTo()` يشتقُّ المفتوحَ من حالةِ الإتمام،
     * فرفعُ الإتمامِ يُعيدُ القفلَ بالضرورة. الشاشةُ تقولُ ذلك في سؤالِ التأكيدِ
     * قبلَ الضغط؛ إخفاؤه يجعلُ الطالبَ يظنُّ أنّه كسرَ الكورس.
     *
     * ⛔ **وعنصرُ الاختبارِ يُرفَضُ صراحةً هنا — وكانَ هذا الموضعُ يقولُ العكس.**
     * الحجّةُ المكتوبةُ كانت «المنعُ يعني طالباً لا يستطيعُ إعادةَ كورسٍ
     * فيه اختبار»، وقياسٌ يقلبُها: إعادةُ الكورسِ قائمةٌ وعنصرُ الاختبارِ يبقى
     * مكتملاً فحسب، بينما رفعُ إتمامِه عن طالبٍ استنفدَ `exams.max_attempts` يضعُ في
     * المقامِ عنصراً لا يمكنُ إتمامُه أبداً. {@see ResetProgress} يتخطّاه في نطاقِ
     * الكورسِ بصمت، وبابُ الدرسِ الواحدِ يقولُ لماذا — فردٌّ بـ`reset_count: 0` على
     * ضغطةٍ مقصودةٍ رفضٌ لا يعرفُ صاحبُه أنّه رفض.
     */
    public function resetLesson(
        Request $request,
        string $enrollmentUuid,
        string $lessonUuid,
        ResetProgress $action,
    ): JsonResponse {
        $enrollment = $this->enrollmentByUuid($enrollmentUuid);
        $lesson = $this->lessonByUuid($lessonUuid);

        // ⚠️ `resetProgress` لا `completeLessons`: الثانيةُ تشترطُ تسجيلاً
        // **نشطاً**، وحالةُ من أنهى الكورسَ `completed` — فإعادةُ استعمالِها
        // كانت سترُدُّ ٤٠٣ على الشخصِ الوحيدِ الذي تعنيه هذه الميزة.
        $this->authorize('resetProgress', $enrollment);

        if ($lesson->course_id !== $enrollment->course_id) {
            return response()->json(['message' => 'This lesson does not belong to the enrolled course.'], 404);
        }

        if (! LessonTypeRegistry::isSelfCompletable(LessonType::from($lesson->type))) {
            return response()->json([
                'message' => 'هذا العنصر يكتمل بتسليم الاختبار، ولا يُتراجع عنه من هنا.',
            ], 422);
        }

        return $this->resetResponse($enrollment, $action->handle($enrollment, $lesson->getKey()));
    }

    /** إعادةُ الكورسِ من أوّلِه: كلُّ إتمامٍ فيه يرجع. */
    public function resetCourse(Request $request, string $enrollmentUuid, ResetProgress $action): JsonResponse
    {
        $enrollment = $this->enrollmentByUuid($enrollmentUuid);

        $this->authorize('resetProgress', $enrollment);

        return $this->resetResponse($enrollment, $action->handle($enrollment, null));
    }

    /** @param  int  $count  عددُ الدروسِ التي رجعَت */
    private function resetResponse(Enrollment $enrollment, int $count): JsonResponse
    {
        $enrollment->refresh();

        return response()->json([
            'reset_count' => $count,
            'progress_pct' => $enrollment->progress_pct,
            'course_completed' => $enrollment->isCompleted(),
        ]);
    }

    /*
    | ⛔ **ثلاثةُ حالّاتٍ باليدِ، لأنّ الربطَ الضمنيَّ يمرُّ من `WorkspaceScope`.**
    |
    | و`WorkspaceContext::id()` يرجعُ إلى `users.last_workspace_id` **للطالبِ
    | كذلك** — وهو مختومٌ لكلِّ من أُضيفَ يوماً إلى مساحةِ عمل
    | (`addWorkspaceMember` · `AcceptInvitation` · البذور). فالنطاقُ يَقرِنُ مساحةً
    | ليست مساحةَ الصفّ، ويُجابُ ٤٠٤ عن كورسٍ أو تسجيلٍ أو درسٍ قائمٍ يملكُه
    | الطالبُ نفسُه. قِيسَ على الإنتاجِ ٢٠٢٦-٠٩-١٤ من بابِ الدَّور، وهذه بقيّةُ
    | العائلةِ نفسِها.
    |
    | ⚠️ **ولا يُوسِّعُ هذا شيئاً**: الحارسُ في كلِّ بابٍ أدناه هو المِلكيّةُ أو
    | السياسة، لا النطاق — `EnrollmentPolicy` تسألُ عن صاحبِ الصفّ،
    | و`CoursePolicy::view()` تفتحُ المنشورَ للجميعِ أصلاً، ودرسٌ من كورسٍ آخرَ
    | مرفوضٌ بمقارنةِ `course_id` كما كان.
    */
    private function courseByUuid(string $uuid): Course
    {
        return Course::query()->withoutWorkspaceScope()->where('uuid', $uuid)->firstOrFail();
    }

    private function enrollmentByUuid(string $uuid): Enrollment
    {
        return Enrollment::query()->withoutWorkspaceScope()->where('uuid', $uuid)->firstOrFail();
    }

    private function lessonByUuid(string $uuid): Lesson
    {
        return Lesson::query()->withoutWorkspaceScope()->where('uuid', $uuid)->firstOrFail();
    }
}
