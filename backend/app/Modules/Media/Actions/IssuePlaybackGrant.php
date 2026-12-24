<?php

declare(strict_types=1);

namespace App\Modules\Media\Actions;

use App\Models\User;
use App\Modules\Courses\Models\Course;
use App\Modules\Courses\Models\Lesson;
use App\Modules\Courses\Support\LessonAudience;
use App\Modules\Identity\Models\AuthSession;
use App\Modules\Media\Exceptions\AccessWithheldException;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Media\Models\PlaybackGrant;
use App\Modules\Tenancy\Support\Permissions;
use App\Modules\Tenancy\Support\Roles;
use App\Shared\Actions\Action;
use App\Shared\Contracts\AccountStanding;
use App\Shared\Contracts\AssistantScopeDirectory;
use App\Shared\Contracts\EnrollmentDirectory;
use App\Shared\Contracts\SessionContentAccess;
use App\Shared\Support\CountedNoun;
use App\Shared\Support\WorkspacePermission;
use DomainException;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use RuntimeException;

/**
 * The single door to watching anything.
 *
 * The entitlement check lives here rather than in a FormRequest because the
 * Action is the one entrance shared by the API, the seeders and the panel — a
 * rule enforced only in validation is a rule the panel walks around.
 *
 * Re-checked on every issue, never cached against the session: an enrolment that
 * lapses mid-course must stop the next request (FR-010).
 */
class IssuePlaybackGrant extends Action
{
    public function __construct(
        private readonly EnrollmentDirectory $enrollments,
        private readonly SessionContentAccess $sessionContent,
        private readonly AccountStanding $standing,
        private readonly MintPlaybackGrant $mint,
        private readonly AssistantScopeDirectory $assistants,
    ) {}

    /**
     * @throws DomainException when the asset exists but is not playable yet
     * @throws RuntimeException when the viewer is not entitled
     */
    public function handle(
        Lesson $lesson,
        User $viewer,
        AuthSession $session,
        ?string $ipHash = null,
        // The item's own file when omitted. Named explicitly for an attachment,
        // which FR-034 puts behind the same short-lived grant as everything else
        // — a worksheet reachable by a permanent path would be the leak this
        // module exists to remove, wearing a smaller hat.
        ?MediaAsset $asset = null,
    ): PlaybackGrant {
        $asset ??= $lesson->mediaAsset;

        if ($asset === null) {
            throw new RuntimeException('لا يوجد ملف لهذا العنصر.');
        }

        // Entitlement is the LESSON's, whichever of its files is asked for: an
        // attachment travels with the item it hangs on, so a second rule here
        // would be a second thing to keep in step with `mayWatch`.
        if ((int) $asset->owner_id !== (int) $lesson->getKey()
            || $asset->owner_type !== Lesson::class) {
            throw new RuntimeException('لا تملك صلاحية لهذا الإجراء.');
        }

        if (! $this->mayWatch($lesson, $viewer)) {
            throw new RuntimeException('لا تملك صلاحية لهذا الإجراء.');
        }

        $this->assertNotWithheld($lesson, $viewer);

        // The readiness check and the row itself both live in the mint, which is
        // the ONE place a grant is written — see its docblock for why a second
        // insert is the thing being prevented rather than a tidiness argument.
        return $this->mint->handle($asset, $viewer, $session, $ipHash);
    }

    /**
     * The money check, and it is a SEPARATE axis from entitlement (FR-042).
     *
     * Deliberately not folded into {@see self::mayWatch()}: that method answers
     * "may this person see this at all", and a student who owes is entitled — the
     * item is theirs, their sessions stay open, and the refusal has to say so with
     * a number and a way to pay. A false returned from `mayWatch` would carry
     * none of that, and the screen would show the sentence written for a stranger.
     *
     * It sits after every entitlement route rather than inside one, so an
     * attachment asked for through `issueForAsset` is covered by the same line —
     * classification lives on the LESSON and its files inherit it, which is the
     * rule the entitlement check above already follows.
     *
     * ⚠️ RE-ASKED ON EVERY ISSUE (FR-043). Checked once at enrolment it would be a
     * stale snapshot: a student who was paid up in September gets everything in
     * December while owing. Same reasoning that keeps the enrolment check here.
     *
     * The author needs no exemption and gets none: a teacher holds no balance in
     * their own course, and a balance row that does not exist is not withheld.
     * An explicit membership test here would be a second query for a case the
     * predicate already answers.
     */
    private function assertNotWithheld(Lesson $lesson, User $viewer): void
    {
        // `course_id` is NOT NULL on lessons — spec 006's backfill made it so, on
        // the grounds that a session with no course has no price at all. So the
        // classification is the whole condition.
        if (! $lesson->is_high_value) {
            return;
        }

        $courseId = (int) $lesson->course_id;

        // ⚠️ ONE QUESTION, NOT TWO: the verdict and the number are the same walk
        // through the account, the balances and the workspace's exam window, and
        // asking them separately paid for it twice on every refusal.
        $money = $this->standing->refusalFor($viewer, $courseId);

        if (! $money['withheld']) {
            return;
        }

        $needed = $money['credits_needed'];

        // Read past the scope by primary key: the viewer's current workspace is
        // whichever teacher they last visited, and a student studying with three
        // of them would be told their own course does not exist.
        $courseUuid = (string) Course::query()->withoutWorkspaceScope()->whereKey($courseId)->value('uuid');

        throw new AccessWithheldException(
            'هذا الملف موقوف حتى سداد رصيد هذا الكورس. تحتاج '.CountedNoun::of($needed, CountedNoun::SESSIONS_OBJECT).' على الأقل، وتُشترى من صفحة الأرصدة. حصصك المحجوزة ودروسك العادية لا تتأثّر.',
            creditsNeeded: $needed,
            courseUuid: $courseUuid,
        );
    }

    /**
     * Entitlement for one lesson.
     *
     * Four independent routes, in the order that is cheapest to check: a free or
     * preview lesson, ownership of the workspace that produced it, an active
     * enrolment in its course, or — for a lesson published from a live session's
     * recording — a seat in that session.
     *
     * The last one is NOT a special case of enrolment. FR-030 restricts a
     * recording to the people who booked the session, not to the whole cohort,
     * so publishing it as an ordinary lesson without this check would quietly
     * widen access to everyone enrolled in the course.
     */
    public function mayWatch(Lesson $lesson, User $viewer): bool
    {
        if ($lesson->class_session_id !== null) {
            /*
             * A session recording answers to its seat, and the workspace
             * shortcut below is deliberately NOT applied to it.
             *
             * Every enrolled student is a member of their teacher's workspace,
             * so letting membership open a recording would hand the hour to the
             * entire register — including the students who were not in the room
             * and were never charged for it (FR-030). Only someone who can run
             * the workspace's sessions gets in without a seat.
             */
            /*
             * ⛔ ٠٣٥ · FR-008 — THE SEAT STOPPED BEING THE QUESTION, and BOTH
             * SPELLINGS MOVE TOGETHER. `mayWatchMany()` below is a hand-written
             * bulk copy of this branch and it is the door the CURRICULUM SCREEN
             * goes through; changing one alone is exactly the «two doors
             * disagreeing» that made a paid-for recording unopenable in ٠١٨,
             * with the roles reversed.
             *
             * The administrative arm is untouched: only somebody who can run the
             * workspace's sessions gets in without having received the hour.
             */
            // ⛔ The administrative arm is a staff branch, so a confined
            // assistant runs it for their own courses only — or the lesson page
            // (which asks the scope) refuses what this video still serves.
            return ($lesson->isVisibleChain() && $this->sessionContent
                ->mayOpenSessionContent($viewer, (int) $lesson->class_session_id))
                || ($this->managesSessionsOf($viewer, (int) $lesson->workspace_id) && $this->inAssistantScope($viewer, $lesson));
        }

        /*
        | ⛔ ٠٢٦ — **وهذا هو البابُ الرابعُ الذي أسقطَته الخطّةُ أوّلَ مرّة.**
        |
        | البابُ الذي يخدُمُ الملفَّ فعلاً هو هذا، لا `LessonGate`. فبدونَ هذا
        | السؤالِ يصيرُ الصفُّ مخفيّاً من المنهجِ والفيديو يُخدَمُ لمن يحملُ
        | المعرّف — «بابانِ يختلفان»، وهو بعينِه ما جعلَ تسجيلاً **مدفوعاً**
        | غيرَ قابلٍ للفتحِ في ٠١٨ بالأدوارِ معكوسة.
        |
        | ⚠️ **وموضعُه قبلَ اختصارِ العضويّةِ أسفلَه**، والصنفُ يستثني المؤلّفَ
        | بنفسِه — **بدورِ المحورِ لا بمجرّدِ العضويّة**. والسطرُ التالي يسألُ
        | العضويّةَ وحدَها، فعضوٌ بدورِ «طالب» (وهي ستّةُ صفوفٍ مقيسةٌ على قاعدةٍ
        | حقيقيّة) يُعَدُّ مؤلّفاً هناك ويُمنَحُ فيديوَ **مسوَّدة**. عطلٌ قائمٌ
        | قبلَ هذه المواصفةِ وخارجَ نطاقِها، مرفوعٌ للمالكِ ولم يُمَسَّ هنا —
        | وهذا السؤالُ يُغلِقُه للعناصرِ المقصورةِ وحدَها.
        */
        $hidden = LessonAudience::hiddenFor($viewer, $lesson);

        if ($hidden !== null) {
            return false;
        }

        // ⛔ التوأمُ الجمليُّ لفرعِ `EnrollmentController::showLessonForViewer()`:
        // البابانِ يتحرّكانِ معاً أو تُفتَحُ الصفحةُ ويُرفَضُ الفيديو (عطبُ ٠١٨).
        if ($viewer->isSuperAdmin()) {
            return true;
        }

        // The author's side, and it comes BEFORE the visibility check on purpose:
        // watching back the video you just uploaded to a draft item is what the
        // authoring surface is for. A student is not a workspace member — the only
        // writers of that pivot are `AcceptInvitation` and `CreateWorkspace`, so
        // enrolling does not grant it.
        /*
        | ⛔ **والشرطُ دورُ المحورِ لا مجرّدُ العضويّة.** قِيسَ على قاعدةٍ
        | حقيقيّةٍ في ٢٠٢٦-٠٩-٠٩: `workspace_members` تحملُ **ستّةَ صفوفٍ بدورِ
        | `student`** — فمدرّسٌ أو دعوةٌ أو بذرةٌ تضعُ طالباً في مساحةِ عمل،
        | و«عضوٌ ⇒ مؤلّف» يفتحُ لأولئكَ الستّةِ **مسوّداتِ الكورسِ كلَّها**
        | قبلَ كلِّ فحصٍ للحالةِ تحتَه. والسؤالُ بالنفيِ كما في
        | `User::teachesOnPlatform()`، فدورٌ مخصَّصٌ مجهولٌ يسقطُ نحوَ المنعِ لا
        | نحوَ الفتح.
        */
        /*
        | ⛔ **And a confined assistant authors their own courses only.** The
        | pivot role says «staff of this workspace», not «of this course», so an
        | assistant confined to one course was granted the DRAFT videos of every
        | other course here. Outside the scope they fall through to the student's
        | route below. `EnrollmentController::showLessonForViewer()` asks the same.
        */
        if ($viewer->workspaces()
            ->wherePivot('role', '!=', Roles::STUDENT)
            ->where('workspaces.id', $lesson->workspace_id)
            ->exists()
            && $this->inAssistantScope($viewer, $lesson)) {
            return true;
        }

        // Everyone else needs the item to be published, and its chapter and section
        // with it. This check did not exist: a student enrolled in the course got a
        // playing grant for a draft lesson's video, and `is_free`/`is_preview`
        // below — which open the file to a signed-out visitor — were read before
        // any status at all, so an unfinished free lesson was public.
        if (! $lesson->isVisibleChain()) {
            return false;
        }

        // An open lesson opens without an enrolment only inside a LIVE course
        // (`Lesson::courseIsLive()`, QA 2026-10-29); an enrolled student reaches
        // it through the line below either way.
        if ($lesson->isOpen() && $lesson->courseIsLive()) {
            return true;
        }

        return $this->enrollments->hasActiveEnrollment($viewer, (int) $lesson->course_id);
    }

    /**
     * Entitlement for many lessons at once, in a fixed number of queries.
     *
     * Reads the viewer's entitlement once and filters in memory, so issuing
     * grants for a course listing does not scale with its length (SC-011).
     *
     * @param  iterable<Lesson>  $lessons
     * @return array<int, bool> keyed by lesson id
     */
    public function mayWatchMany(iterable $lessons, User $viewer): array
    {
        $lessons = $lessons instanceof EloquentCollection
            ? $lessons
            : new EloquentCollection(is_array($lessons) ? $lessons : iterator_to_array($lessons));

        // ⛔ والتوأمُ الجمليُّ لـ`mayWatch()` هنا كذلك، قبلَ أيِّ استعلام: شرطٌ
        // في أحدِ الصيغتَينِ وحدَه ثقبٌ يُبلَغُ من المُنادي الآخَر.
        if ($viewer->isSuperAdmin()) {
            return array_fill_keys(
                array_map(intval(...), $lessons->modelKeys()),
                true,
            );
        }

        // Which of these are published, chain and all — ONE query for the list,
        // asked through the same scope the student-facing readers use.
        //
        // Per-row `isVisibleChain()` was the first attempt and `PlaybackGrantTest`
        // rejected it: `loadMissing` on a single model is a round trip per parent,
        // so a fixed-cost method became four queries and then more. Reading the
        // scope also means this cannot drift from `visibleToStudents` — the risk
        // that put the status check in only one of the two entitlement paths to
        // begin with.
        $visibleIds = array_flip(
            Lesson::query()
                ->withoutGlobalScopes()
                ->whereIn('lessons.id', $lessons->modelKeys())
                ->visibleToStudents()
                ->pluck('lessons.id')
                ->all(),
        );

        $courseIds = array_flip($this->enrollments->activeCourseIdsFor($viewer));
        // The bulk twin of `courseIsLive()` — one query for the list, and only
        // for an OPEN lesson the viewer is not enrolled behind: the ordinary
        // curriculum page of an enrolled student pays nothing for it (SC-011).
        $liveCourseIds = array_flip(Lesson::liveCourseIds(array_values(array_unique(array_map(
            static fn (Lesson $row): int => (int) $row->course_id,
            array_filter(
                [...$lessons],
                static fn (Lesson $row): bool => $row->isOpen() && ! isset($courseIds[$row->course_id]),
            ),
        )))));
        // التوأمُ الجمليُّ للسؤالِ نفسِه: الدورُ لا العضويّة (انظرْ `mayWatch()`).
        $workspaceIds = array_flip($viewer->workspaces()
            ->wherePivot('role', '!=', Roles::STUDENT)
            ->pluck('workspaces.id')
            ->all());

        // ⛔ ٠٢٦ — التوأمُ الجمليُّ لسؤالِ `mayWatch()`، والتهجئتانِ تتحرّكانِ معاً:
        // هذا هو البابُ الذي تمرُّ منه **شاشةُ المنهج**، وشرطٌ في أحدِهما
        // وحدَه ثقبٌ يُبلَغُ من المنادي الآخَر. ويُسأَلُ مرّةً واحدةً للقائمةِ كلِّها.
        $hiddenAmong = LessonAudience::hiddenAmong($viewer, $lessons);

        /*
         * The seat lookup is paid for only when a recording is actually in the
         * list. A course of ordinary lessons is the common case, and charging it
         * two extra queries plus a permission load for a rule it never reaches
         * would trade SC-011 for nothing.
         */
        $openSessionIds = null;
        /** @var array<int, bool> $mayManageSessions */
        $mayManageSessions = [];

        // Asked once for every recording on the page, never per row — the N+1
        // this method exists to remove, and the contract's bulk form is what
        // makes the two spellings read one implementation.
        $recordedSessionIds = array_values(array_unique(array_filter(array_map(
            static fn (Lesson $row): ?int => $row->class_session_id === null
                ? null
                : (int) $row->class_session_id,
            [...$lessons],
        ), static fn (?int $id): bool => $id !== null)));

        /*
         * And the same for withholding: one read of the whole withheld set, paid
         * for only when a classified item is actually in the list, then filtered
         * in memory (SC-011). Asking the contract per row is an N+1 by
         * construction — which is why the contract forbids it inside a Resource.
         */
        $withheldCourseIds = null;

        $allowed = [];

        foreach ($lessons as $lesson) {
            $lessonId = (int) $lesson->getKey();

            if (($hiddenAmong[$lessonId] ?? null) !== null) {
                $allowed[$lessonId] = false;

                continue;
            }

            // Same ordering as mayWatch(), and for the same reason: a recording
            // must not be opened by workspace membership.
            if ($lesson->class_session_id !== null) {
                $openSessionIds ??= array_flip(
                    $this->sessionContent->openableSessionIds($viewer, $recordedSessionIds),
                );
                $mayManageSessions[(int) $lesson->workspace_id] ??= $this->managesSessionsOf($viewer, (int) $lesson->workspace_id);

                $allowed[$lessonId] = (isset($visibleIds[$lessonId]) && isset($openSessionIds[(int) $lesson->class_session_id]))
                    || ($mayManageSessions[(int) $lesson->workspace_id] && $this->inAssistantScope($viewer, $lesson));
            } elseif (isset($workspaceIds[$lesson->workspace_id]) && $this->inAssistantScope($viewer, $lesson)) {
                // The author, who may watch their own unfinished work.
                $allowed[$lessonId] = true;
            } else {
                // The status chain, in the same order as mayWatch() — including
                // before the free/preview shortcut, which opens a file to a
                // signed-out visitor. The two methods answer one question and a
                // condition present in only one of them is a hole reachable
                // through whichever caller uses the other.
                $allowed[$lessonId] = isset($visibleIds[$lessonId])
                    && (($lesson->isOpen() && isset($liveCourseIds[$lesson->course_id])) || isset($courseIds[$lesson->course_id]));
            }

            /*
             * The money veto, applied to whatever the branches above decided —
             * NOT inside one of them. A revision recording is both a classified
             * asset and a session recording, and hanging this off the ordinary
             * branch alone would let the highest-value item in the spec's own list
             * («تسجيلات المراجعة») walk straight past it.
             *
             * Authors and session managers come out unscathed without a special
             * case: neither holds a balance in the course, and a balance row that
             * does not exist is not withheld.
             */
            if ($allowed[$lessonId] && $lesson->is_high_value) {
                $withheldCourseIds ??= array_flip($this->standing->withheldCourseIdsFor($viewer));

                $allowed[$lessonId] = ! isset($withheldCourseIds[$lesson->course_id]);
            }
        }

        return $allowed;
    }

    /**
     * Spec 010 · FR-005 — whether an assistant confinement leaves this lesson's
     * course to the viewer. True for everybody who is not a confined assistant,
     * so it narrows the staff branches and never opens anything. Memoised per
     * request by the directory, so the bulk form pays one read per workspace.
     */
    private function inAssistantScope(User $viewer, Lesson $lesson): bool
    {
        // `lessons.course_id` is NOT NULL (spec 006's backfill).
        return $this->assistants->mayActOnCourse(
            $viewer,
            (int) $lesson->workspace_id,
            (int) $lesson->course_id,
        );
    }

    /**
     * The administrative arm of a recording: `sessions.manage` asked of the
     * LESSON's workspace (security scan 2026-10-10, F3). Asked of the ambient
     * team, every self-registered teacher — owner of a workspace of their own —
     * watched every other tenant's class recordings by uuid. The super admin
     * keeps the pass `can()` gave them through `Gate::before`.
     */
    private function managesSessionsOf(User $viewer, int $workspaceId): bool
    {
        return $viewer->isSuperAdmin()
            || WorkspacePermission::holds($viewer, $workspaceId, Permissions::SESSIONS_MANAGE);
    }
}
