<?php

declare(strict_types=1);

namespace App\Modules\Marketplace\Http\Resources;

use App\Modules\Courses\Enums\LessonType;
use App\Modules\Courses\Models\Course;
use App\Modules\Courses\Models\Lesson;
use App\Modules\Courses\Models\LessonCohortScope;
use App\Modules\Courses\Support\MarkdownRenderer;
use App\Modules\Courses\Support\TrialLessonRule;
use App\Modules\Marketplace\Models\TeacherProfile;
use App\Modules\Tenancy\Enums\WorkspaceType;
use App\Shared\Support\TeacherContactName;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/**
 * The course's own public page.
 *
 * Hand-written key by key and walked by `PublicExposureTest` against
 * `PublicFieldAllowlist::COURSE_DETAIL` and the nested shapes. Never
 * `parent::toArray()`: that publishes every column the table gains next, to
 * every anonymous visitor, with no decision from anyone.
 *
 * ⚠️ THE PRICE IS HERE ON PURPOSE, AND ONLY HERE. 006 · FR-021هـ took it off
 * browsing cards and left it on «the buyable unit's own page» — this is that
 * page, and until 023 it did not exist.
 *
 * ⚠️ NO ITEM CARRIES A MEDIA PATH, AND ONLY ONE KIND CARRIES A uuid. The title,
 * the kind and the duration are the promise being made; an identifier is an
 * invitation to try the playback endpoint with it — which is still true of every
 * item that HAS something there to open.
 *
 * ⛔ SPEC 032 AMENDS 023 · FR-005/SC-004 DELIBERATELY AND NARROWLY: an `embed`
 * item has no media asset at all, so its uuid opens nothing at that endpoint,
 * and without it a visitor has no way to point at the free preview lesson —
 * which is the whole of US2. See `PublicFieldAllowlist::CURRICULUM_ITEM`.
 *
 * @mixin Course
 */
class PublicCourseDetailResource extends JsonResource
{
    use PublishesSubject;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            // Published for display — the address is the uuid (see
            // ReadPublicCourse: a slug is unique inside one workspace only).
            'slug' => $this->slug,
            'title' => $this->title,
            // Markdown, rendered at display time. A stored `content_html` would
            // be a second copy of the same words drifting from its source at the
            // first typo fix, with a teacher's keyboard attached to an XSS sink.
            'description' => $this->description,
            // Markdown (written in the rich editor), rendered per response — never stored.
            'description_html' => MarkdownRenderer::toHtml($this->description),
            'cover_url' => $this->cover_path === null ? null : asset('storage/'.$this->cover_path),
            /*
            | The promotional video's ID on the teacher's own channel (018).
            |
            | ⚠️ THE ID, NEVER A URL OR A READY-MADE EMBED ADDRESS. The embed
            | address is a display detail built on each side from the id; put it
            | in the payload and the host becomes part of a stored, shared public
            | contract that cannot be changed without a version.
            |
            | `null` covers BOTH «no video» and «awaiting review», and does not
            | distinguish them on purpose: telling a visitor that something is
            | hidden pending approval is telling them it exists.
            */
            'promo_video_id' => $this->hasApprovedPromoVideo() ? $this->promo_video_id : null,
            /*
            | Spec 040 — the course's «حصة تجريبية» when visitors may watch it NOW:
            | the same `TrialLessonRule::scopeEligible()` the guest door applies,
            | so the button never points at a 404. One query; the course itself is
            | already public (this resource renders only a listed course).
            */
            'trial' => $this->trialShape(),
            'subject' => $this->subjectShape(),
            'grade_level' => $this->grade_level,
            'teacher' => $this->teacherShape(),
            /*
            | «تواصل مع المدرّس» (2026-09-28): the workspace the private
            | conversation is keyed on, and the name the button carries — the
            | course's teacher with the academy in brackets. A uuid and a name,
            | the same two things `EnrollmentResource` already sends a student.
            */
            'contact' => $this->contactShape(),
            'type' => $this->course_type,
            'lessons_count' => (int) ($this->getAttribute('lessons_count') ?? 0),
            'duration_seconds' => $this->duration_seconds,
            'price_minor' => $this->price_minor,
            'currency' => $this->currency,
            // Courses carry no reviews of their own yet. Borrowing the teacher's
            // score would rate the wrong thing, and a zero would read as a bad
            // course rather than an unrated one.
            'average_rating' => null,
            'enrolled_count' => (int) ($this->getAttribute('enrolled_count') ?? 0),
            'private_session_minutes' => $this->private_session_minutes,
            'curriculum' => $this->curriculumShape(),
        ];
    }

    /**
     * The author (FR-004) — and the same two conditions the card's byline asks.
     *
     * A Resource must not assume its caller applied a scope: `WorkspaceScope`
     * adds no condition for a guest, so the day this is rendered from a query
     * that forgot `publiclyListed()`, this is what keeps the page from linking
     * to a profile that refuses to open. Both attributes come from the eager
     * load the Action already paid for, so it costs nothing.
     *
     * @return array{uuid: string, slug: string|null, name: string, photo_url: string|null, trust_score: int|null, trust_score_band: string}|null
     */
    private function teacherShape(): ?array
    {
        // ⛔ THE COURSE'S TEACHER, NEVER `creator` (2026-09-30): an assistant
        // who created the course was bylined as its teacher. {@see Course::teacherUser()}
        $creator = $this->teacherUser();
        $profile = $this->teacherProfileForListing();

        if ($creator === null || $profile === null) {
            return null;
        }

        if (! $profile->is_publicly_listed || $profile->approval_status !== TeacherProfile::STATUS_APPROVED) {
            return null;
        }

        return [
            'uuid' => (string) $profile->uuid,
            'slug' => $profile->slug,
            'name' => $creator->name,
            'photo_url' => $profile->photo_path === null ? null : asset('storage/'.$profile->photo_path),
            'is_verified' => (bool) $profile->is_verified,
            // ⚠️ A score below the data threshold is `null` with band
            // `building`, never `0` — a zero reads as «rated badly» about a
            // teacher nobody has rated yet.
            'trust_score' => $profile->trust_score,
            'trust_score_band' => $profile->trustScoreBand(),
        ];
    }

    /** @return array{workspace_uuid: string, course: string, name: string}|null */
    private function contactShape(): ?array
    {
        $workspace = $this->relationLoaded('workspace') ? $this->workspace : null;

        if ($workspace === null) {
            return null;
        }

        return [
            'workspace_uuid' => (string) $workspace->uuid,
            // Which teacher's thread this page opens.
            'course' => (string) $this->uuid,
            'name' => TeacherContactName::of(
                $this->teacherUser()?->name,
                $workspace->name,
                $workspace->type === WorkspaceType::Teacher->value,
            ),
        ];
    }

    /**
     * Sections → chapters → titles, grouped from the one flat ordered read the
     * Action performed.
     *
     * Grouping here rather than issuing a query per level: a nested eager load
     * would be three reads and this is one, and the ordering is already the
     * teaching order (section, chapter, lesson) that access itself is derived
     * from.
     *
     * @return list<array{title: string, chapters: list<array{title: string, items: list<array<string, mixed>>}>}>
     */
    private function curriculumShape(): array
    {
        /** @var Collection<int, Lesson> $lessons */
        $lessons = $this->getRelationValue('curriculumLessons') ?? collect();

        $narrowed = $this->narrowedLessonIds($lessons);

        $sections = [];

        foreach ($lessons->groupBy(fn (Lesson $lesson): int => (int) $lesson->section_id) as $inSection) {
            $chapters = [];

            foreach ($inSection->groupBy(fn (Lesson $lesson): int => (int) $lesson->chapter_id) as $inChapter) {
                $items = [];

                foreach ($inChapter as $lesson) {
                    $item = [
                        'title' => (string) $lesson->title,
                        'kind' => (string) $lesson->type,
                    ];

                    // Spec 032 · FR-018 — omitted entirely when it is zero. The
                    // column defaults to 0 and the teacher writes it by hand, so
                    // a zero means «not written»: «٠ دقيقة» is a lie, not a
                    // blank. The reader already draws nothing for a missing key.
                    if ((int) $lesson->duration_seconds > 0) {
                        $item['duration_seconds'] = (int) $lesson->duration_seconds;
                    }

                    /*
                    | Spec 032 · FR-019.
                    |
                    | ⛔ `isPubliclyReadable()`, NEVER `isOpen()`. The two keys
                    | below are what makes the row clickable, and the public
                    | lesson door measures with the first — so advertising with
                    | the second publishes PERMANENTLY DEAD LINKS: an open
                    | uploaded video would render clickable and answer the 404
                    | that means «no such thing», leaving neither the visitor nor
                    | the teacher a reason.
                    |
                    | ABSENT on every other item, never null: the shape of the
                    | data is what stops a link being built (`CourseCurriculum`'s
                    | own docblock).
                    */
                    if ($lesson->isPubliclyReadable() && ! isset($narrowed[(int) $lesson->getKey()])) {
                        $item['uuid'] = (string) $lesson->uuid;
                        $item['is_open'] = true;
                    } elseif ($lesson->isOpen()) {
                        /*
                        | ⛔ **درسٌ فتحَه المدرّسُ عمداً وكانت الصفحةُ العامّةُ
                        | تقولُ عنه «بعد التسجيل» — وهذا عطلٌ لا نقصُ ميزة.**
                        |
                        | `isPubliclyReadable()` أعلاه تشترطُ `embed`، وهو شرطٌ
                        | صحيحٌ لأنّه يقرّرُ **بناءَ الرابط**: معرّفُ فيديوٍ
                        | مرفوعٍ في حمولةٍ عامّةٍ دعوةٌ إلى نقطةِ التشغيل. فكانَ
                        | الفيديو المرفوعُ الموسومُ «متاح بلا تسجيل» يسقطُ إلى
                        | فرعِ القفلِ كأنّ المدرّسَ لم يوسِمْه أصلاً — الوسمُ له
                        | قارئٌ عندَ **المنح** ولا قارئَ عندَ **الإعلان**.
                        |
                        | وهذا المفتاحُ يُعلِنُ ولا يفتح: **بلا `uuid`**، فلا
                        | رابطَ يُبنى ولا شيءَ يُجرَّبُ على نقطةِ التشغيل، والجملةُ
                        | المكتوبةُ في المستودعِ كلِّه — «شكلُ البيانات هو ما
                        | يمنعُ بناءَ الرابط» — تبقى صحيحةً بحرفِها.
                        |
                        | والاسمُ `free_with_account` لا `is_free`: العمودُ
                        | `lessons.is_free` يعني «بلا مقابلٍ داخلَ الكورس»،
                        | و`isOpen()` هي `is_free || is_preview`. مفتاحٌ باسمِ
                        | العمودِ يحملُ معنىً أوسعَ منه تهجئةٌ ثانيةٌ تختلفُ عن
                        | الأولى عندَ أوّلِ قارئ.
                        |
                        | ⛔ **ومعه `uuid` الآن — وهذا نقضٌ مقصودٌ للفقرةِ أعلاه**
                        | (قرارُ المالكِ ٢٠٢٦-٠٩-٢٤: «مفتوحٌ لكلِّ حسابٍ مسجَّل»).
                        | الجملةُ كانت طريقاً مسدوداً يقطعُه القارئُ إلى نهايتِه:
                        | تَعِدُ بأنّ الحسابَ يفتحُ الدرسَ ولا رابطَ إليه. والمعرّفُ
                        | لا يفتحُ شيئاً لزائر — نقطةُ التشغيلِ و`/learn/lessons`
                        | خلفَ `auth:sanctum` — ويفتحُ لمن دخلَ ما قرّرَ المالكُ أن
                        | يُفتَحَ له بالضبط، من البابَينِ معاً (`mayWatch()` وفرعُ
                        | الدرسِ المفتوحِ في `showLessonForViewer()`).
                        | و`is_open` يبقى غائباً: هو «يُقرَأُ بلا حساب».
                        |
                        | ⚠️ **إلّا على عنصرٍ ضيّقَ المدرّسُ جمهورَه** (مجموعةٌ
                        | بعينِها، أو إفراجٌ بحصّة): `LessonAudience` يُخفيه عن
                        | كلِّ من ليسَ من ذلكَ الجمهور، فرابطٌ إليه هنا ميّتٌ لكلِّ
                        | قارئٍ لهذه الصفحةِ تقريباً. يبقى مُعلَناً بلا رابط.
                        */
                        if (! isset($narrowed[(int) $lesson->getKey()])) {
                            $item['uuid'] = (string) $lesson->uuid;
                        }

                        $item['free_with_account'] = true;
                    }

                    $items[] = $item;
                }

                $chapters[] = [
                    'title' => (string) $inChapter->first()?->chapter?->title,
                    'items' => $items,
                ];
            }

            $sections[] = [
                'title' => (string) $inSection->first()?->section?->title,
                'chapters' => $chapters,
            ];
        }

        return $sections;
    }

    /**
     * The open items whose teacher narrowed their audience — a group, or a
     * release tied to a session — keyed by id.
     *
     * ⚠️ ONE query for the whole tree, and none at all when no row could need
     * it: this Resource renders the anonymous, uncached course page, and a
     * per-row read here is an N+1 by construction.
     *
     * The two axes are the ones `LessonAudience` asks; the release axis is a
     * column already loaded, the group axis is `lesson_cohort_scopes`.
     *
     * @param  Collection<int, Lesson>  $lessons
     * @return array<int, true>
     */
    private function narrowedLessonIds(Collection $lessons): array
    {
        $candidates = $lessons->filter(
            static fn (Lesson $lesson): bool => $lesson->isOpen(),
        );

        if ($candidates->isEmpty()) {
            return [];
        }

        $narrowed = [];

        foreach ($candidates as $lesson) {
            if ($lesson->release_session_id !== null) {
                $narrowed[(int) $lesson->getKey()] = true;
            }
        }

        foreach (LessonCohortScope::query()
            // Tenant-owned, read on a public page: for a signed-in reader from
            // another workspace the scope would AND their own workspace here and
            // find nothing, publishing a link the door then refuses.
            ->withoutWorkspaceScope()
            ->whereIn('lesson_id', $candidates->map(
                static fn (Lesson $lesson): int => (int) $lesson->getKey(),
            )->values()->all())
            ->pluck('lesson_id') as $lessonId) {
            $narrowed[(int) $lessonId] = true;
        }

        return $narrowed;
    }

    /** @return array{title: string, kind: string, duration_seconds?: int}|null */
    private function trialShape(): ?array
    {
        if ($this->trial_lesson_id === null) {
            return null;
        }

        $lesson = Lesson::query()
            ->withoutWorkspaceScope()
            ->whereKey($this->trial_lesson_id)
            ->where('course_id', $this->getKey())
            ->tap(fn ($query) => TrialLessonRule::scopeEligible($query))
            ->with('mediaAsset')
            ->first();

        if ($lesson === null) {
            return null;
        }

        $isVideo = $lesson->type === LessonType::Video->value;
        $duration = (int) ($isVideo ? ($lesson->mediaAsset->duration_seconds ?? $lesson->duration_seconds) : $lesson->duration_seconds);

        $shape = ['title' => (string) $lesson->title, 'kind' => $isVideo ? 'video' : 'embed'];

        // Absent rather than 0: «not written» is not «zero minutes».
        if ($duration > 0) {
            $shape['duration_seconds'] = $duration;
        }

        return $shape;
    }
}
