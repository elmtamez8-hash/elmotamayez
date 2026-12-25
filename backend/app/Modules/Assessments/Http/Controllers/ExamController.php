<?php

declare(strict_types=1);

namespace App\Modules\Assessments\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Assessments\Actions\PublishExam;
use App\Modules\Assessments\Http\Requests\StoreExamRequest;
use App\Modules\Assessments\Http\Requests\UpdateExamRequest;
use App\Modules\Assessments\Http\Resources\ExamResource;
use App\Modules\Assessments\Models\Exam;
use App\Modules\Assessments\Support\StudentScope;
use App\Modules\Courses\Enums\LessonType;
use App\Modules\Courses\Models\Course;
use App\Modules\Courses\Models\Lesson;
use App\Modules\Courses\Support\LessonAudience;
use App\Modules\Tenancy\Support\Permissions;
use App\Shared\Contracts\AssistantScopeDirectory;
use App\Shared\Contracts\EnrollmentDirectory;
use App\Shared\Support\StaffScope;
use App\Shared\Support\WorkspaceContext;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ExamController extends Controller
{
    public function index(Request $request, EnrollmentDirectory $enrollments, AssistantScopeDirectory $assistants): JsonResponse
    {
        $this->authorize('viewAny', Exam::class);

        $user = $this->currentUser($request);
        $manages = $user->can(Permissions::EXAMS_VIEW);

        // Spec 010 · FR-005 — the courses a confined assistant works on, or
        // `null` for everybody who is not confined (the `GradingController::queue`
        // idiom). Only the managing branch asks: a student's slice is below.
        $contextId = app(WorkspaceContext::class)->id();
        $scoped = $manages && $contextId !== null
            ? $assistants->scopedCourseIdsFor($user, $contextId)
            : null;

        $exams = Exam::query()
            /*
             | ⚠️ THE STUDENT'S OWN SLICE, AND WITHOUT IT THERE IS NO CONDITION AT
             | ALL. `WorkspaceScope` adds nothing when the context is null, which
             | it always is for a student — so this list answered any signed-in
             | student with every published paper on the PLATFORM. See
             | {@see StudentScope} for the measurement and the second predicate.
             |
             | Applied FIRST so its own group closes before the status
             | disjunction below opens: two `orWhere`s at one level is how the
             | filter beneath them stopped biting.
             */
            /*
             | ⛔ ٠٢٦ · FR-018 — **والإخفاءُ داخلَ هذه المجموعةِ نفسِها، لا بعدَها.**
             |
             | `$manages` يعني عضواً بدورٍ غيرِ `student` — و`LessonAudience`
             | يستثني المؤلّفَ بنفسِه، فسؤالُه لقارئٍ كهذا استعلامٌ جوابُه معروفٌ
             | سلفاً. ودورُ `student` لا يحملُ `exams.view` (قِيسَ في
             | `RolePermissionMatrix`)، فلا قارئَ يقعُ بينَ الحالتَين.
             |
             | ⚠️ **والصفُّ يُسقَطُ ولا يُوصَف**: «هذا لمجموعةٍ أخرى» فوقَ بطاقةِ
             | ورقةٍ تقولُ لطالبٍ إنّ هناكَ امتحاناً لا يخصُّه، وهو ما لم يكنْ
             | ليعرفَه ولا فعلَ له يفتحُه.
             */
            ->when(! $manages, fn ($q) => StudentScope::forReader($q, $user, $enrollments)
                ->whereNotIn('id', $this->hiddenExamIds($user, $enrollments)))
            /*
             | ⛔ A CONFINED ASSISTANT'S LIST IS THEIR OWN COURSES — every status,
             | the ground `ExamPolicy`'s staff abilities answer — PLUS the
             | published papers of courses they are actively ENROLLED in, the
             | student door `ExamPolicy::view()` falls through to (so a course's
             | exam tab is not empty for an assistant who studies there). A
             | course-less exam matches neither arm: the directory refuses it.
             |
             | Grouped, and applied before the status disjunction below, for the
             | reason written there.
             */
            ->when($scoped !== null, fn ($q) => $q->where(fn ($own) => $own
                ->where(fn ($mine) => StaffScope::whereCourseIn($mine, 'course_id', $scoped ?? [], $assistants->mayActOnCourse($user, (int) $contextId, null)))
                ->orWhere(fn ($studied) => $studied
                    ->where('status', 'published')
                    ->whereIn('course_id', $enrollments->activeCourseIdsFor($user)))))
            /*
             | ⚠️ THE STATUS DISJUNCTION IS GROUPED, AND IT HAS TO BE.
             |
             | It used to be `where(published)->orWhere(status != published)` at
             | the top level. Append any further condition after that and SQL
             | precedence reads the whole thing as
             | «published OR (draft AND course-match)» — so every published exam
             | in the workspace escapes the course filter, for the one reader who
             | also holds EXAMS_VIEW. A student never reaches the OR, so a student
             | fixture cannot see it.
             */
            ->where(fn ($q) => $q
                ->where('status', 'published')
                ->when($manages, fn ($inner) => $inner->orWhere('status', '!=', 'published')))
            /*
             | ⚠️ MATCHED THROUGH THE RELATION, SO AN UNKNOWN UUID MATCHES NOTHING.
             | The `ClassSessionController@index` idiom, character for character,
             | and for its reasons: no `exists:` rule (Laravel's is a raw query
             | with no tenant condition, and would confirm a guessed uuid before
             | any policy runs), and an unresolvable value returns an EMPTY list
             | rather than the unfiltered one — a tab headed «اختبارات هذه المادّة»
             | that silently drops its filter shows every paper on the platform.
             */
            ->when(
                $request->query('course'),
                // `none` is «بلا كورس» (spec 043) — already inside what this reader may see.
                fn ($q, $uuid) => $uuid === 'none'
                    ? $q->whereNull('course_id')
                    : $q->whereHas('course', fn ($course) => $course->where('uuid', $uuid)),
            )
            ->withCount('questions')
            /*
             | The reader's own attempts, in one load rather than one per card —
             | FR-017 asks the tab to show results beside each exam, and a
             | Resource runs once per row.
             |
             | ⚠️ NARROWED EXACTLY AS `StartAttempt::guardAttemptLimit()` IS, and
             | no further. That Action counts non-practice attempts and says
             | nothing about submission, so an abandoned in-progress sitting
             | spends a chance — filtering `submitted_at` here would show a
             | student «لك محاولة باقية» beside a button the server refuses. The
             | Resource splits the two questions instead: the COUNT is the
             | Action's number, and the score is read from submitted rows.
             |
             | Practice IS excluded, for the Action's own reason: a revision run
             | must not eat a graded chance (FR-026أ).
             */
            ->with(['attempts' => fn ($q) => $q
                ->where('student_user_id', $user->getKey())
                ->where('is_practice', false)])
            ->orderByDesc('created_at')
            ->paginate(15);

        /*
        | ⛔ **`->response()->getData(true)`، ولا شيءَ سواه.**
        |
        | `response()->json(Resource::collection($paginator))` **لا تُنادي
        | `toResponse()` أبداً**، فيسقطُ الغلافُ في صمتٍ ويصيرُ الردُّ مصفوفةً
        | عاريةً بلا `data` ولا `links` ولا `meta`. والقرّاءُ الثلاثةُ في
        | الواجهةِ يكتبونَ `res.data ?? []` — وهو `undefined` على مصفوفة — فكانت
        | **كلُّ قائمةِ اختباراتٍ في المنتَجِ فارغةً**: شاشةُ الطالبِ تقولُ «لا
        | اختبارات متاحة الآن»، وتبويبُ الكورسِ صفرٌ، و«إدارة الاختبارات» تقولُ
        | للمدرّسِ إنّه لم يكتبْ ورقةً قطّ. الخادمُ وحدَه كانَ المخطئَ، فالإصلاحُ
        | سطرٌ ولا يتغيّرُ في الواجهةِ حرف.
        |
        | ⚠️ **وما أبقاه هو أنّ الفهرسَ لم يكنْ له اختبارُ شكلٍ قطّ** — كلُّ
        | اختباراتِه تسألُ عن المحتوى: عنوانٌ حاضرٌ وآخرُ غائب، وكلاهما صحيحٌ
        | على المصفوفةِ العاريةِ كما على المغلَّفة. الشكلُ يُكتَبُ مع الإصلاح
        | (`ExamIndexShapeTest`)، وإلّا عادَ بعدَ أوّلِ تعديل.
        */
        $collection = ExamResource::collection($exams);
        $collection->collection?->each(fn (ExamResource $row): ExamResource => $row->asListRow());

        return response()->json($collection->response()->getData(true));
    }

    /**
     * معرّفاتُ الاختباراتِ المخفيّةِ عن هذا الطالبِ — «لمن هذا العنصرُ ومتى يظهر».
     *
     * ⚠️ **الحكمُ من `LessonAudience` لا من شرطٍ مكتوبٍ هنا.** عضويّةُ المجموعةِ
     * وحالُ الحصّةِ يمكنُ التعبيرُ عنهما بـSQL، وتلكَ هي التهجئةُ الثانيةُ التي
     * تفترقُ عن الأولى عندَ أوّلِ محورٍ يُضاف — وأربعةُ أبوابٍ تقرأُ هذا الحكمَ
     * اليوم.
     *
     * ⚠️ **ومُضيَّقٌ بكورساتِ الطالبِ التي يُضيّقُ بها `StudentScope` نفسُه**،
     * فلا يُقرَأُ من الشجرةِ ما لا يُمكِنُ أن يظهرَ في هذه القائمةِ أصلاً.
     *
     * @return list<int>
     */
    private function hiddenExamIds(User $user, EnrollmentDirectory $enrollments): array
    {
        $courseIds = $enrollments->activeCourseIdsFor($user);

        if ($courseIds === []) {
            return [];
        }

        return array_values(LessonAudience::hiddenLessons($user, Lesson::query()
            ->withoutWorkspaceScope()
            ->where('type', LessonType::Exam->value)
            ->whereNotNull('reference_id')
            ->whereIn('course_id', $courseIds))
            ->map(static fn (Lesson $lesson): int => (int) $lesson->reference_id)
            ->all());
    }

    /**
     * ⛔ ٠٢٦ · FR-018 — **والمعرّفُ بابٌ كالقائمة.**
     *
     * الفهرسُ يُسقِطُ الورقةَ المقصورةَ وبدءُ المحاولةِ يرفضُها، وهذه النقطةُ
     * كانت تردُّ عنوانَها ووصفَها ومدّتَها وعددَ أسئلتِها لمن يحملُ المعرّف —
     * «بابانِ يختلفان»، وهو ما يسجّلُه هذا المستودعُ مرّاتٍ.
     *
     * ⚠️ **و٤٠٤ لا ٤٠٣.** أنّ ورقةً بهذا المعرّفِ موجودةٌ هو نفسُه خبرٌ: الرمزُ
     * يُسقِطُ الصفَّ من المنهجِ ومن الفهرس، فمَن بلغَ هنا إنّما طرَقَ المعرّفَ
     * مباشرةً — و«ليست لمجموعتك» تُخبِرُه بوجودِ شيءٍ ما كانَ ليعرفَه.
     */
    public function show(Request $request, string $examUuid): JsonResponse
    {
        $exam = Exam::forStudentDoor($examUuid);

        $this->authorize('view', $exam);

        $placements = Lesson::query()
            ->withoutWorkspaceScope()
            ->referencing(LessonType::Exam->value, (int) $exam->getKey())
            ->get();

        // ورقةٌ بلا عنصرٍ في شجرةٍ لا محورَ لها تُسأَلُ عنه — والصنفُ يستثني
        // المؤلّفَ بنفسِه، فلا يُستثنى هنا ثانية.
        abort_if(LessonAudience::hidesAny($this->currentUser($request), $placements), 404);

        return response()->json(ExamResource::make($exam->loadCount('questions')));
    }

    public function store(StoreExamRequest $request): JsonResponse
    {
        $workspaceId = app(WorkspaceContext::class)->id();

        if ($workspaceId === null) {
            return response()->json(['message' => 'تعذّر تحديد مكان عملك. أعد تحميل الصفحة.'], 422);
        }

        $validated = self::resolveCourse($request->validated());

        // Spec 010 · FR-005 — a confined assistant sets exams for their own
        // courses only, never for none (see `ExamPolicy::placeInCourse()`).
        StaffScope::authorizePlacement(Gate::inspect('placeInCourse', [Exam::class, $workspaceId, self::courseIdOf($validated['course_id'] ?? null)]), 'course');

        /*
        | ⛔ `status` IS A PUBLISH WHEN IT IS NOT A DRAFT (security scan 2026-10-10,
        | F10). The requests accept it and the model mass-assigns it, so a role
        | holding `exams.create` and not `exams.publish` — the default
        | assistant-teacher — released an exam by sending it. The screens send
        | `draft` and publish through `POST /exams/{exam}/publish`.
        */
        abort_if(
            ($validated['status'] ?? 'draft') !== 'draft' && ! $this->currentUser($request)->can(Permissions::EXAMS_PUBLISH),
            403,
        );

        $exam = Exam::create(array_merge($validated, ['workspace_id' => $workspaceId]));

        return response()->json(ExamResource::make($exam), 201);
    }

    public function update(UpdateExamRequest $request, Exam $exam): JsonResponse
    {
        // ⚠️ `UpdateExamRequest::authorize()` asks the permission and nothing
        // else, so without this line the policy's workspace and assistant-scope
        // checks were never asked on an edit.
        $this->authorize('update', $exam);

        $validated = self::resolveCourse($request->validated());

        /*
        | The course the edit leaves it in, asked as well as the one it is in:
        | otherwise a confined assistant moves their own exam to a far course, or
        | to none, by naming it. ⚠️ An ABSENT `course_id` leaves the exam where it
        | is and an explicit null moves it to none — `validated()` drops an absent
        | key, so `?? null` would read every title-only edit as a move to no
        | course and refuse it.
        */
        $target = array_key_exists('course_id', $validated) ? $validated['course_id'] : $exam->course_id;
        StaffScope::authorizePlacement(Gate::inspect('placeInCourse', [Exam::class, (int) $exam->workspace_id, self::courseIdOf($target)]), 'course');

        // A CHANGE of status is a publish, an unpublish or an archive — the
        // publish door's question, not the edit's (security scan F10).
        if (($validated['status'] ?? null) !== null && $validated['status'] !== (string) $exam->getRawOriginal('status')) {
            $this->authorize('publish', $exam);
        }

        $exam->update($validated);

        return response()->json(ExamResource::make($exam->fresh()));
    }

    /**
     * `course` (a uuid, what the screens send) becomes `course_id` before
     * anything reads the payload — and never reaches `create()`/`update()`,
     * which mass-assign it as-is. Present wins over `course_id`; an explicit
     * null moves the exam to none; absent leaves `course_id` as sent (or not).
     *
     * The workspace scope bites on the lookup, and the request's
     * `WorkspaceRules::exists()` has already refused a foreign uuid.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private static function resolveCourse(array $validated): array
    {
        if (! array_key_exists('course', $validated)) {
            return $validated;
        }

        $uuid = $validated['course'];
        unset($validated['course']);

        $validated['course_id'] = $uuid === null
            ? null
            : Course::query()->where('uuid', $uuid)->value('id');

        return $validated;
    }

    private static function courseIdOf(mixed $courseId): ?int
    {
        return is_numeric($courseId) ? (int) $courseId : null;
    }

    public function publish(Exam $exam, PublishExam $action): JsonResponse
    {
        $this->authorize('publish', $exam);

        try {
            return response()->json(ExamResource::make($action->handle($exam)));
        } catch (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function destroy(Exam $exam): JsonResponse
    {
        $this->authorize('delete', $exam);

        $exam->delete();

        return response()->json(null, 204);
    }
}
