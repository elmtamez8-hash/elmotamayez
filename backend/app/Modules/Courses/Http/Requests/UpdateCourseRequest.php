<?php

declare(strict_types=1);

namespace App\Modules\Courses\Http\Requests;

use App\Modules\Courses\Enums\CourseVisibility;
use App\Modules\Courses\Models\Course;
use App\Modules\Courses\Support\CourseStage;
use App\Modules\Courses\Support\PromoVideoUrl;
use App\Modules\Payments\Enums\Currency;
use App\Modules\Tenancy\Support\Permissions;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCourseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::COURSES_UPDATE) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'string', 'max:255'],
            /*
            | `sometimes` rather than `required`: a PATCH that changes only the
            | price must not be refused for omitting a field it is not touching.
            | It may not be sent EMPTY, though — clearing it would put a course
            | back into the state this rule exists to end.
            */
            'subject' => ['sometimes', 'uuid'],
            'description' => ['nullable', 'string', 'max:3000'],
            // The stage — see {@see CourseStage}. Reaches `update()` as an
            // ordinary fillable column; there is nothing to resolve.
            'grade_level' => CourseStage::rules(),
            /*
            | `sometimes` and NOT `required`, unlike the create door: a PATCH
            | that changes only the price must not be refused for omitting a
            | field it is not touching. It reaches `update()` as an ordinary
            | fillable column — there is nothing to resolve.
            */
            'course_type' => ['sometimes', 'string', Rule::in(Course::types())],
            /*
            | ⚠️ UNIQUE ACROSS THE PLATFORM, NOT WITHIN THE WORKSPACE.
            | `/courses/{slug}` is one namespace read by guests, so the index behind
            | this rule carries no `workspace_id` — and without the rule a teacher
            | who types a slug another teacher already holds gets a raw integrity
            | violation instead of a sentence under the field.
            |
            | ⚠️ AND `Rule::unique` IS A RAW QUERY WITH NO GLOBAL SCOPE ON IT,
            | which is exactly what is wanted here and is why `WorkspaceRules` is NOT
            | used: the question is whether ANY course on the platform holds this
            | address.
            |
            | ⚠️ AND A SOFT-DELETED COURSE STILL HOLDS ITS SLUG — deliberately, and
            | that is why this rule does not add `whereNull('deleted_at')`. Freed,
            | a deleted course's public URL (and every search result pointing at
            | it) would start serving whichever course in ANY workspace claimed it
            | next. The unique index agrees, and so does `CourseSlug::taken()`.
            */
            // ⛔ No character that breaks a URL segment (QA 2026-10-29: «../../admin x»
            // was stored, and the course's public page could never be reached).
            'slug' => ['nullable', 'string', 'max:255', 'not_regex:/[\/\\\\?#%\s]|\.\./u', 'not_regex:/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', Rule::unique('courses', 'slug')->ignore($this->courseBeingEdited())],
            'price_minor' => ['nullable', 'integer', 'min:0'],
            'currency' => ['nullable', 'string', Rule::enum(Currency::class)],
            'is_sequential' => ['nullable', 'boolean'],
            // «كورس مجاني» — the only thing that makes a course free.
            'is_free_enrollment' => ['sometimes', 'boolean'],
            /*
            | ⛔ ظهورُ الكورس قرارُ المدرّس (قرارُ المالك 2026-09-26): عامٌّ افتراضاً،
            | وله أن يجعلَه خاصّاً. قبلَه لم يكنْ هذا الحقلُ مقبولاً هنا، وكان
            | `CreateCourseDTO` يفترضُ «خاص» — فكلُّ كورسٍ ينشرُه مدرّسٌ من شاشتِه
            | يُجيبُ ٤٠٤ للزوّارِ حتى يقلبَه موظّفٌ من اللوحة. `hidden` قيمةُ المنصّةِ
            | وحدَها ولا تُقبَلُ من المدرّس.
            */
            'visibility' => ['sometimes', 'string', Rule::in([CourseVisibility::Public->value, CourseVisibility::Private->value])],
            /*
            | The private session's length (023 · FR-016أ). Bounded because the
            | column is an `unsignedSmallInteger`: SQLite stores any integer in
            | one and MySQL in strict mode rejects it, so a value only the
            | production database refuses is a value no local test can see.
            */
            'private_session_minutes' => ['nullable', 'integer', 'min:15', 'max:480'],
            /*
            | The promotional video's link (018 · FR-007). Refused HERE, at the
            | door — a link accepted now and judged at display time is a row
            | sitting in the database waiting to be embedded.
            |
            | ⚠️ THE RULE CALLS `PromoVideoUrl`, IT DOES NOT RESTATE IT. A second
            | pattern here and in the action is the two-spellings defect, and its
            | failure direction is a string reaching an `iframe src` through
            | whichever door was not updated. The action checks again anyway,
            | because Filament and the seeders arrive with no form behind them.
            |
            | `null` is how a teacher removes the video.
            */
            'promo_video_url' => ['nullable', 'string', 'max:2048', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && trim($value) !== '' && ! PromoVideoUrl::accepts($value)) {
                    $fail('الرابط غير مقبول. الصق رابط فيديو من يوتيوب، مثل https://youtu.be/… أو https://www.youtube.com/watch?v=…');
                }
            }],
        ];
    }

    /**
     * The row this request is editing, so its own slug is not read as taken.
     *
     * Route-model binding hands back a `Course` here, but the container types
     * the parameter as `object|string` — a route CAN be reached with the raw
     * segment, and `->getKey()` on a string is a fatal error rather than a
     * validation failure. Null means «ignore nothing», which is the safe answer:
     * the rule then refuses a slug the row already holds, and the worst case is
     * a save that has to be told the value is unchanged.
     */
    private function courseBeingEdited(): ?int
    {
        $course = $this->route('course');

        return $course instanceof Course ? (int) $course->getKey() : null;
    }
}
