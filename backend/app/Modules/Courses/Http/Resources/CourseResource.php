<?php

declare(strict_types=1);

namespace App\Modules\Courses\Http\Resources;

use App\Modules\Courses\Models\Course;
use App\Modules\Courses\Models\Lesson;
use App\Modules\Courses\Support\MarkdownRenderer;
use App\Modules\Courses\Support\TrialLessonRule;
use App\Modules\Learning\Http\Resources\CohortResource;
use App\Modules\Tenancy\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

/** @mixin Course */
class CourseResource extends JsonResource
{
    /**
     * ⚠️ THE GROUPS ARE STAMPED IN FROM OUTSIDE, NEVER FETCHED HERE — the rule
     * Learning's own `CohortResource` already carries (named in prose, because
     * `Modules/Courses` may not import `Modules/Learning`). A Resource runs once
     * per row, so asking `CohortDirectory` in
     * `toArray()` is one query per course plus one schedule read per course; the
     * caller asks once for the whole page and passes the answer in. An unstamped
     * resource sends an empty list rather than reaching for one.
     *
     * ⚠️ A SETTER RATHER THAN A SECOND CONSTRUCTOR ARGUMENT, and that is not
     * taste. `Resource::collection()` maps with `mapInto()`, which passes the
     * COLLECTION KEY as the second argument — so a two-argument constructor
     * turns every `CourseResource::collection(...)` in the tree into a
     * `TypeError: must be of type array, int given`, at runtime, on endpoints
     * that have nothing to do with groups.
     *
     * @var list<array<string, mixed>>
     */
    private array $cohorts = [];

    /** @param  list<array<string, mixed>>  $cohorts */
    public function withCohorts(array $cohorts): static
    {
        $this->cohorts = $cohorts;

        return $this;
    }

    /**
     * Who teaches it — {@see Course::teacherUser()} — stamped by the management
     * list, where an owner with co-teachers could not tell whose course was
     * whose (co-teacher journey 2026-10-22). Unstamped, the key is absent.
     */
    private ?string $teacherName = null;

    public function withTeacherName(?string $name): static
    {
        $this->teacherName = $name;

        return $this;
    }

    /**
     * Why the course is not publicly reachable — stamped in by the AUTHOR's
     * reads only (`CourseController::show()` / `publish()` / `unpublish()`),
     * never computed here: it walks `workspace` and `creator.teacherProfile`,
     * and a Resource runs once per row on the index. Unstamped, the key is
     * absent — and a student reading `/courses/{uuid}` is never told whether
     * the teacher's workspace is in the marketplace.
     *
     * @var list<string>|null
     */
    private ?array $publicListingBlockers = null;

    /** @param  list<string>  $blockers  {@see Course::publicListingBlockers()} */
    public function withPublicListingBlockers(array $blockers): static
    {
        $this->publicListingBlockers = $blockers;

        return $this;
    }

    /**
     * Whether the reader may switch this course between public and private —
     * stamped in by the author's reads alongside the blockers, never computed
     * here (a pivot query per row on the index). Unstamped, the key is absent.
     *
     * ⛔ The screen hides «ظهور الكورس» on it rather than guessing from the
     * role: the server's `CoursePolicy::changeVisibility()` is the one answer.
     */
    private ?bool $canChangeVisibility = null;

    public function withVisibilityControl(bool $allowed): static
    {
        $this->canChangeVisibility = $allowed;

        return $this;
    }

    /**
     * Whether the reader may move the course's price — «كورس مجاني», the price
     * and the currency (owner decision 2026-09-30). Stamped beside the
     * visibility answer, for its reasons; unstamped, the key is absent.
     * `CoursePolicy::changePricing()` is the one answer.
     */
    private ?bool $canChangePricing = null;

    public function withPricingControl(bool $allowed): static
    {
        $this->canChangePricing = $allowed;

        return $this;
    }

    /**
     * Whether the reader may choose the course's «حصة تجريبية» (spec 040) —
     * `CoursePolicy::chooseTrialLesson()`, stamped beside pricing for the same
     * reasons; unstamped, the trial keys are absent.
     */
    private ?bool $canChooseTrial = null;

    public function withTrialControl(bool $allowed): static
    {
        $this->canChooseTrial = $allowed;

        return $this;
    }

    /**
     * A row of the index, read only as a two-line card summary
     * (`/manage/courses`): `description_excerpt` (plain text, ≤ 200 characters)
     * replaces the Markdown source and its full render. The single reads —
     * show, store, update, publish — keep both, for the edit form and
     * `MarkdownText`.
     */
    private bool $listRow = false;

    public function asListRow(): static
    {
        $this->listRow = true;

        return $this;
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        // A video still waiting for review, or refused, is between its author and the platform.
        $edits = $request->user()?->can(Permissions::COURSES_UPDATE) ?? false;

        return [
            'uuid' => $this->uuid,
            'title' => $this->title,
            /*
            | The subject the course teaches — required on every write since the
            | day it was found NULL on 77 of 77 rows. Sent as a pair so the edit
            | form can preselect it without a second lookup, and `whenLoaded` so a
            | list that does not eager-load it pays nothing.
            */
            'subject' => $this->whenLoaded('subject', fn (): ?array => $this->subject === null ? null : [
                'uuid' => (string) $this->subject->uuid,
                'label' => (string) $this->subject->name,
            ]),
            /*
            | ⚠️ THE SPELLING OF `PublicCourseCardResource:31`, CHARACTER FOR
            | CHARACTER, AND THE COVER WAS MISSING ONLY FROM THE AUTHENTICATED
            | SIDE. A visitor browsing the marketplace saw the course's cover on
            | its card; the student who bought it saw a page with no image on it
            | at all, because this resource never carried the field.
            |
            | Two spellings of one URL diverge at the first change to the storage
            | disk — and the half nobody opened is the half that breaks.
            */
            'cover_url' => $this->cover_path === null ? null : asset('storage/'.$this->cover_path),
            /*
            | ⚠️ THE STAGE, AND IT HAD NO WRITER AT ALL UNTIL NOW — `subject_id`'s
            | history, one column along. It has been fillable since 006 and named
            | by {@see \Database\Seeders\TaxonomySeeder} as half of the
            | `(subject, grade_level)` settlement-rate key, and no request, form,
            | Action or seeder ever assigned it: NULL on 95 of 96 rows, measured
            | 2026-09-09. So the stage filter this field exists for could only
            | ever have offered one option.
            |
            | The bare slug, matching `grade_levels.slug` — the same undefended
            | text the rate lookup and the `grade:{slug}` leaderboard key carry.
            | The Arabic label is the catalogue's and is read from
            | `/signup/grade-levels`, never restated here.
            */
            'grade_level' => $this->grade_level,
            'slug' => $this->slug,
            'description' => $this->unless($this->listRow, fn (): ?string => $this->description),
            // Markdown (written in the rich editor), rendered per response — never stored.
            'description_html' => $this->unless($this->listRow, fn (): string => MarkdownRenderer::toHtml($this->description)),
            'description_excerpt' => $this->when($this->listRow, fn (): string => Str::limit(MarkdownRenderer::toPlainText($this->description), 200)),
            'price_minor' => $this->price_minor,
            'currency' => $this->currency,
            'status' => $this->status,
            'is_published' => $this->isPublished(),
            'visibility' => $this->visibility,
            // للمدرّسِ وحدَه أن يقلبَه (قرارُ المالك 2026-09-26) — see the setter.
            'can_change_visibility' => $this->when($this->canChangeVisibility !== null, fn (): ?bool => $this->canChangeVisibility),
            // والسعرُ و«مجاني» كذلك (قرارُ المالك 2026-09-30) — see the setter.
            'can_change_pricing' => $this->when($this->canChangePricing !== null, fn (): ?bool => $this->canChangePricing),
            // Spec 040 — the course's «حصة تجريبية», for the author's screens only.
            'can_choose_trial' => $this->when($this->canChooseTrial !== null, fn (): ?bool => $this->canChooseTrial),
            'trial_lesson_uuid' => $this->when($this->canChooseTrial !== null, fn (): ?string => $this->trial_lesson_id === null
                ? null
                : Lesson::query()->withoutWorkspaceScope()->whereKey($this->trial_lesson_id)->value('uuid')),
            'trial_status' => $this->when($this->canChooseTrial !== null, fn (): ?string => TrialLessonRule::statusFor($this->resource)),
            /*
            | «هل يصلُ الناسُ إلى هذا الكورس؟» — للمدرّسِ وحدَه (2026-09-26).
            | `listed` هو `isPubliclyListed()` نفسُه، و`blockers` أسبابُ الرفضِ
            | رموزاً لا جُملاً: الشاشةُ تملكُ الكلمات.
            */
            'public_listing' => $this->when($this->publicListingBlockers !== null, fn (): array => [
                'listed' => $this->publicListingBlockers === [],
                'blockers' => $this->publicListingBlockers,
            ]),
            'is_sequential' => $this->is_sequential,
            // ⚠️ لم يكنْ يُرسَلُ قطُّ، فشاشةُ تعديلِ الكورسِ لا تستطيعُ حتّى أن
            // تقرأَ النوعَ الذي صارَت تكتبُه.
            'course_type' => $this->course_type,
            /*
            | ⛔ **الواقعُ بجانبِ الإعلان، لأنّ الشاشةَ تحتاجُ أن تقولَ إنّهما
            | اختلفا.** `course_type` ما أعلنَه المدرّس؛ هذا ما في الجدول. ومَن
            | كتبَ «مسجّل» ثمّ جدولَ حصصاً يقرأُ في شاشةِ التعديلِ جملةً تقولُ
            | له ذلك — بدلَ أن يكتشفَه من طالبٍ يشتكي أنّ جدولَه اختفى.
            |
            | ⚠️ **الفهرسُ والعرضُ يُحمِّلانِ السمةَ بـ`withExists`، والأربعةُ
            | الباقيةُ في المتحكِّمِ لا.** فالقراءةُ تمرُّ بـ`hasClassSessions()`،
            | التي تقرأُ المُحمَّلَ إن وُجِدَ وتسألُ الجدولَ إن لم يوجد — إملاءُ
            | `recordingLesson`. جملةٌ هنا كانت تقولُ «يُحمَّلُ دائماً» وهي غيرُ
            | صحيحة، وسمةٌ غائبةٌ كانت تُقرَأُ `false` في صمت.
            */
            'has_sessions' => $this->resource->hasClassSessions(),
            'private_session_minutes' => $this->private_session_minutes,
            /*
            | The promo video as its OWNER sees it (018 · US2).
            |
            | The status travels here and never on the public payload: the
            | teacher needs to know why their button is not showing, and a
            | visitor being told something is hidden pending approval is being
            | told it exists. Two resources, two audiences — and this one is not
            | walked by `PublicFieldAllowlist`.
            */
            'promo_video_id' => $edits || $this->resource->hasApprovedPromoVideo() ? $this->promo_video_id : null,
            'promo_video_status' => $edits ? $this->promo_video_status : null,
            'is_free' => $this->isFree(),
            'is_free_enrollment' => (bool) $this->is_free_enrollment,
            'language' => $this->language,
            'duration_seconds' => $this->duration_seconds,
            'created_at' => $this->created_at,
            'sections' => CourseSectionResource::collection($this->whenLoaded('sections')),
            // Empty when nothing stamped one in — see the constructor.
            'cohorts' => $this->cohorts,
            'teacher_name' => $this->when($this->teacherName !== null, fn (): ?string => $this->teacherName),
            // Spec 043: the STORED teacher, null = «بلا مدرس» (the owner places it).
            'teacher' => $this->whenLoaded('teacher', fn (): ?array => $this->teacher === null ? null : [
                'uuid' => (string) $this->teacher->uuid,
                'name' => (string) $this->teacher->name,
            ]),
        ];
    }
}
