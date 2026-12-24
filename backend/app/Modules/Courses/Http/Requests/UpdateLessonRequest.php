<?php

declare(strict_types=1);

namespace App\Modules\Courses\Http\Requests;

use App\Modules\Courses\Enums\ExamGate;
use App\Modules\Courses\Enums\LessonType;
use App\Modules\Courses\Models\Course;
use App\Modules\Courses\Models\Lesson;
use App\Modules\Courses\Rules\AcceptedEmbedUrl;
use App\Modules\Courses\Support\MarkdownRenderer;
use App\Shared\Support\WorkspaceRules;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class UpdateLessonRequest extends FormRequest
{
    public function authorize(): bool|Response
    {
        return Gate::inspect('manageLessons', $this->route('course'));
    }

    /**
     * `type` is absent on purpose: changing it can discard content, so it goes
     * through ChangeLessonType, which reports what will be lost first.
     *
     * `class_session_id` is absent for a harder reason. It decides that a
     * recording is watched by whoever held a SEAT in that session rather than by
     * whoever enrolled in the course, and it is written by the 005 listener and
     * nothing else. An authoring surface that could set it could hand any
     * lesson's entitlement to an arbitrary session's attendees.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var Course|null $course */
        $course = $this->route('course');

        $chapterRule = WorkspaceRules::exists('course_chapters', 'uuid');

        if ($course !== null) {
            $chapterRule->where('course_id', $course->getKey());
        }

        $cohortRule = WorkspaceRules::exists('cohorts', 'uuid');

        if ($course !== null) {
            $cohortRule->where('course_id', $course->getKey());
        }

        $sessionRule = WorkspaceRules::exists('class_sessions', 'uuid');

        if ($course !== null) {
            $sessionRule->where('course_id', $course->getKey());
        }

        return [
            'chapter_uuid' => ['sometimes', 'string', $chapterRule],
            /*
            | ٠٢٦ · FR-001 — «لمن هذا العنصر».
            |
            | ⛔ **`sometimes` و«فارغةٌ = للجميع» شرطانِ لا واحد.** الغيابُ يعني
            | «لم أذكرِ المحورَ فاتركْه كما هو» — وكلُّ حفظٍ من شاشةِ التحرير
            | يُرسِلُ حقولاً لا يذكرُ هذا فيها؛ والمصفوفةُ الفارغةُ تعني «ألغِ
            | التضييق». فبلا `sometimes` يمحو كلُّ حفظِ عنوانٍ كلَّ نطاقٍ على
            | العنصر، بصمت.
            |
            | ⚠️ **والقاعدةُ `WorkspaceRules::exists` لا `exists:`**: الثانيةُ
            | استعلامٌ خامٌّ خارجَ النطاقِ التنظيميّ. وهي هنا **لصياغةِ الرسالةِ
            | تحتَ حقلِها**؛ الحارسُ الحقيقيُّ في `SaveLessonAudience` التي
            | تُحوِّلُ كلَّ معرّفٍ عبرَ `resolveCohortId($uuid, $courseId)` —
            | فالبذورُ ولوحةُ الإدارةِ تبلغُ الفعلَ بلا نموذجِ طلبٍ إطلاقاً.
            */
            'cohort_uuids' => ['sometimes', 'array'],
            'cohort_uuids.*' => ['string', $cohortRule],
            /*
            | 026 - FR-006 - when does this item appear.
            |
            | `sometimes` + `nullable`, and the two mean different things: an
            | absent key is silence, while an explicit null is the teacher
            | UNLINKING the item so it appears now. That null is the escape
            | hatch FR-008 demands for a session that was neither delivered nor
            | cancelled, and `nullable` is what keeps it out of the "required"
            | arm of validation and inside `validated()`, where the controller
            | reads it with `array_key_exists`.
            |
            | The course condition is the real point: without it a teacher can
            | pin their item to another teacher's session, which may never be
            | delivered - and the item then vanishes from every one of their own
            | students for ever, with no screen saying why.
            */
            'release_session_uuid' => ['sometimes', 'nullable', 'string', $sessionRule],
            'title' => ['sometimes', 'string', 'max:255'],
            'content' => ['nullable', 'string', 'max:'.MarkdownRenderer::MAX_LENGTH],
            /*
            | Spec 032 · FR-002/FR-004.
            |
            | ⚠️ THE TYPE IS READ FROM THE STORED ROW, NEVER FROM THE PAYLOAD.
            | This request carries no `type` at all — changing it is a different
            | door (`ChangeLessonTypeRequest`) — so a condition written against
            | `$this->input('type')` answers null on EVERY edit and the whole of
            | FR-004 silently vanishes from the editing path, with nothing to say
            | so.
            |
            | ⚠️ AND `max:2048`, NOT 500. The same column is capped at 2048 today
            | for `link`; an unexplained narrower cap on one column is two
            | spellings of one length. What is stored is a few dozen characters
            | either way.
            */
            'external_url' => $this->storedType() === LessonType::Embed->value
                ? ['nullable', 'string', 'max:2048', new AcceptedEmbedUrl]
                : ['nullable', 'string', 'url', 'starts_with:https://', 'max:2048'],
            'reference_uuid' => ['nullable', 'string'],
            'exam_gate' => ['nullable', Rule::enum(ExamGate::class)],
            'duration_seconds' => ['nullable', 'integer', 'min:0'],
            'is_preview' => ['nullable', 'boolean'],
            'is_free' => ['nullable', 'boolean'],
            // FR-041 — the teacher classifies their own content. Nullable, so an
            // untouched checkbox is not an instruction to clear the flag.
            'is_high_value' => ['nullable', 'boolean'],
        ];
    }

    /** The type of the row being edited — the only place it can be read here. */
    private function storedType(): ?string
    {
        $lesson = $this->route('lesson');

        return $lesson instanceof Lesson ? $lesson->type : null;
    }
}
