<?php

declare(strict_types=1);

namespace App\Modules\Courses\Actions;

use App\Models\User;
use App\Modules\Courses\DTOs\CreateCourseDTO;
use App\Modules\Courses\Enums\CourseVisibility;
use App\Modules\Courses\Events\CourseCreated;
use App\Modules\Courses\Models\Course;
use App\Modules\Courses\Support\CourseSlug;
use App\Modules\Courses\Support\CourseTeacherProfile;
use App\Modules\Courses\Support\SubjectResolver;
use App\Modules\Payments\Support\BillingSettings;
use App\Modules\Tenancy\Support\Roles;
use App\Shared\Actions\Action;
use App\Shared\Contracts\AssistantScopeDirectory;
use App\Shared\Support\WorkspaceContext;
use App\Shared\Traits\LogsActivity;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class CreateCourse extends Action
{
    use LogsActivity;

    public function __construct(private readonly AssistantScopeDirectory $scope) {}

    public function handle(CreateCourseDTO $dto, User $creator): Course
    {
        /*
        | ⚠️ RESOLVED HERE, AND A UUID THAT NAMES NOTHING IS REFUSED. `subjects`
        | is platform reference data with no workspace column, so an `exists` rule
        | would have been correct for once — but the Action is what the seeders and
        | the panel reach with no request behind them, which is where the rule
        | belongs (the repository's standing rule about business rules living in
        | the Action).
        */
        $subjectId = SubjectResolver::id($dto->subjectUuid);

        /*
        | ⛔ **الرفضُ هنا لا في الطلبِ وحدَه، لأنّ الطلبَ بابٌ واحدٌ من ثلاثة.**
        |
        | `courses.course_type` وُلِدَ في ٢٠٢٦-٠٨-٠١ بقيمةٍ افتراضيّةٍ `recorded`
        | و**بلا كاتبٍ في الشجرةِ كلِّها**: لا طلبٌ ولا فعلٌ ولا شاشة. فكلُّ كورسٍ
        | أنشأَه مدرّسٌ بيدِه يقولُ «مسجَّل» عن تصنيفٍ لم يختَرْه أحد — ٦ من ٧ على
        | الإنتاج (قِيسَ ٢٠٢٦-٠٩-١٥)، ومنها كورسٌ يحملُ ثماني حصصٍ حيّةٍ ومجموعةً
        | مفتوحة.
        |
        | و«مطلوب» في `CreateCourseRequest` تحرسُ بابَ الواجهةِ وحدَه: صفحةُ
        | إنشاءٍ في لوحةِ Filament تبني الصفَّ بـ`new Model($data)` ولا تبلغُ
        | `FormRequest` أصلاً. فالقاعدةُ هنا، حيثُ يضعُ هذا المستودعُ كلَّ قاعدةِ
        | عمل.
        |
        | ⚠️ **ولا يشملُ ذلكَ البذور، ولا يجوزُ أن يُقالَ إنّه يشملُها.** لا بذرةَ
        | في الشجرةِ تُنادي هذا الفعلَ (`grep -rn CreateCourse database/` فارغ)،
        | وهي تكتبُ داخلَ `Model::unguarded()` — فكلُّ بذرةٍ تكتبُ العمودَ بيدِها
        | أو تأخذُ القيمةَ الافتراضيّة. هذه الجملةُ كانت تقولُ «البابُ الوحيدُ
        | الذي يمرُّ منه الثلاثة»، وهي ادّعاءُ شمولٍ يُنهي المراجعةَ بلا أن
        | يحسمَها.
        */
        if ($dto->courseType === null || ! in_array($dto->courseType, Course::types(), true)) {
            // `DomainException` لا `InvalidArgumentException`: `bootstrap/app.php`
            // يَعرِضُ الأولى ٤٢٢ على `api/*` ولا يَعرِفُ الثانيةَ أصلاً — فرفضٌ
            // بجملةٍ عربيّةٍ كانَ سيخرجُ ٥٠٠.
            throw new DomainException('اختر نوع الكورس: فردي أو جماعي أو مسجّل.');
        }

        /*
        | ⛔ ظهورُ الكورسِ قرارُ مدرّسِه وحدَه (قرارُ المالك 2026-09-26). المساعدُ
        | يُنشئُ الكورسَ فيأخذُ الافتراضيَّ «عام» — ولا يُسأَلُ إلا عن غيرِه، فطلبٌ
        | يُعيدُ القيمةَ الافتراضيّةَ صراحةً لا يُرفَض. هنا لا في الطلب، لأنّ
        | الفعلَ هو البابُ الذي يمرُّ منه كلُّ من يُنشئ.
        */
        if ($dto->visibility !== CourseVisibility::Public->value) {
            Gate::forUser($creator)->authorize('chooseVisibility', Course::class);
        }

        /*
        | ⛔ والسعرُ قرارُ المدرّسِ كذلك (قرارُ المالك 2026-09-30) — «كورس مجاني»
        | يفتحُ الكورسَ لكلِّ طالبٍ بلا دفع، وكانَ المساعدُ يختارُه بلا سؤال.
        | يُسأَلُ عن غيرِ الافتراضيِّ وحدَه (مدفوع، سعرُ صفر، عملةُ المنصّة)،
        | فالمساعدُ يُنشئُ الكورسَ ويُسعِّرُه مدرّسُه.
        */
        if ($this->setsPricing($dto)) {
            Gate::forUser($creator)->authorize('choosePricing', Course::class);
        }

        /*
        | ⚠️ ONE TRANSACTION FOR THE ROW AND ITS ANNOUNCEMENT. {@see CourseCreated}'s
        | first listener puts the course into a confined assistant's scope; were the
        | two written apart, a failure between them would leave the assistant holding
        | a course that every later edit refuses as «خارج نطاق عملك».
        */
        return DB::transaction(function () use ($dto, $creator, $subjectId): Course {
            return $this->persist($dto, $creator, $subjectId);
        });
    }

    /**
     * Spec 043 — whose course this will be: the creator when they teach here,
     * the linked teacher when an assistant creates it (FR-016), NULL (the
     * owner's to place) for anyone else.
     *
     * ⚠️ THE FIRST STATEMENT LOCKS THE CREATOR'S MEMBERSHIP ROW, and the role is
     * read after it. `HandOverLeaversCourses` takes the same lock before it
     * hands a leaver's courses over, so a course created while its creator is
     * being demoted is either handed over with the rest or created as the
     * demoted person's — never left owned by someone who no longer teaches.
     */
    private function teacherOf(User $creator, int $workspaceId): ?int
    {
        $member = DB::table('workspace_members')
            ->where('workspace_id', $workspaceId)
            ->where('user_id', $creator->getKey());

        (clone $member)->update(['id' => DB::raw('id')]);
        $role = (clone $member)->value('role');

        $this->scope->forgetWorkspace($workspaceId);

        if ($this->scope->isAssistantIn($creator, $workspaceId)) {
            return $this->scope->linkedTeacherOf($creator, $workspaceId)
                ?? throw new DomainException('حسابك غير مربوط بمدرس بعد — اطلب من مالك الأكاديمية أن يربطك بمدرسك.');
        }

        return in_array($role, [Roles::TEACHER, Roles::TENANT_OWNER], true) ? (int) $creator->getKey() : null;
    }

    /** Whether the new course is born away from the defaults on any pricing key. */
    private function setsPricing(CreateCourseDTO $dto): bool
    {
        return $dto->isFreeEnrollment
            || $dto->priceMinor !== 0
            || ($dto->currency !== null && $dto->currency !== app(BillingSettings::class)->currency());
    }

    private function persist(CreateCourseDTO $dto, User $creator, int $subjectId): Course
    {
        $workspaceId = (int) app(WorkspaceContext::class)->id();
        $teacherId = $this->teacherOf($creator, $workspaceId);

        $course = new Course([
            'subject_id' => $subjectId,
            'workspace_id' => $workspaceId,
            'title' => $dto->title,
            'slug' => $dto->slug ?? CourseSlug::for($dto->title),
            'description' => $dto->description,
            'price_minor' => $dto->priceMinor,
            'currency' => $dto->currency ?? app(BillingSettings::class)->currency(),
            'status' => $dto->status,
            'visibility' => $dto->visibility,
            'is_sequential' => $dto->isSequential,
            'is_free_enrollment' => $dto->isFreeEnrollment,
            'grade_level' => $dto->gradeLevel,
            'course_type' => $dto->courseType,
            'created_by' => $creator->getKey(),

            /*
            | ⛔ العمودُ الذي لم يكن يكتبُه أحد. تعليقُه على النموذجِ يقولُ منذُ ٠٠٦
            | إنّه «الذي بدونِه لا يعملُ بحثُ السعرِ المعتمَدِ إطلاقاً» — ولا سطرَ
            | في الشجرةِ كلِّها كان يُسنِدُه، فوُلِدَ كلُّ كورسٍ بـ`NULL` وعادت
            | قائمةُ الحزمِ فارغةً لكلِّ طالبٍ ولكلِّ موظّف، تحتَ جملةٍ تبدو
            | سياسةً لا عطلاً. {@see CourseTeacherProfile} تحملُ القاعدةَ وحدَها.
            |
            | و`null` هنا حالةٌ مشروعةٌ لا خطأ: مدرّسٌ لم يُرسِلْ طلبَه بعدُ لا ملفَّ
            | له، ومساحتُه تحملُ `courses.create` منذُ تسجيلِه (٠٢٥). الرميُ هنا
            | يمنعُ كلَّ مدرّسٍ جديدٍ من التأليفِ حتّى يتقدّم — قرارُ منتَجٍ لم
            | يتّخذْه أحد.
            */
            'teacher_profile_id' => CourseTeacherProfile::resolve($workspaceId, (int) $creator->getKey()),
        ]);
        // Not fillable: an access right (spec 043, research R1).
        $course->forceFill(['teacher_user_id' => $teacherId])->save();
        $this->scope->forgetWorkspace($workspaceId);

        $this->logActivity('created', $course, ['title' => $course->title]);

        CourseCreated::dispatch((int) $course->getKey(), $workspaceId, (int) $creator->getKey());

        return $course;
    }
}
