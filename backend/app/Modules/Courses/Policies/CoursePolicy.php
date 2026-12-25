<?php

declare(strict_types=1);

namespace App\Modules\Courses\Policies;

use App\Models\User;
use App\Modules\Courses\Enums\CourseVisibility;
use App\Modules\Courses\Models\Course;
use App\Modules\Tenancy\Support\Permissions;
use App\Modules\Tenancy\Support\Roles;
use App\Policies\BasePolicy;
use App\Shared\Contracts\AssistantScopeDirectory;
use App\Shared\Contracts\EnrollmentDirectory;
use App\Shared\Support\StaffScope;
use App\Shared\Support\WorkspaceContext;
use Illuminate\Auth\Access\Response;

class CoursePolicy extends BasePolicy
{
    /** The refusal an assistant reads when they try to move a course's visibility. */
    public const VISIBILITY_REFUSAL = 'ظهور الكورس (عام أو خاص) يقرّره مدرّس الكورس وحده.';

    /** The refusal an assistant reads when they try to price a course or make it free. */
    public const PRICING_REFUSAL = 'سعر الكورس وجعله مجانياً يقرّرهما مدرّس الكورس وحده.';

    public const JOIN_LINK_REFUSAL = 'رابط دعوة الطلاب يديره مدرّس الكورس وحده.';

    public const TRIAL_REFUSAL = 'اختيار الحصة التجريبية لمدرّس الكورس أو لمن فوّضه.';

    public function viewAny(User $user): Response
    {
        return $user->can(Permissions::COURSES_VIEW)
            ? Response::allow()
            : Response::deny();
    }

    /*
    | ⛔ **فرعُ «منشور» فوقَ فحصِ المساحة، لأنّ المنشورَ عامٌّ بالتعريف.**
    |
    | `belongsToCurrentWorkspace()` لا يعترضُ على سياقٍ عدم، لكنّه يرفضُ حينَ
    | يُحَلُّ السياقُ إلى مساحةٍ أخرى — و`users.last_workspace_id` مختومٌ لكلِّ
    | طالبٍ أُضيفَ يوماً إلى مساحةِ عمل. فطالبٌ مختومٌ كانَ يُمنَعُ من كورسٍ
    | **منشورٍ** يراهُ في السوقِ ويقرأُ صفحتَه، لمجرَّدِ أنّ مدرِّسَه غيرُ مدرِّسِه.
    |
    | The workspace is a question about drafts, not about the published: the
    | draft branch below stays behind the check, and since 2026-09-26 it asks
    | COURSES_UPDATE or the author, never COURSES_VIEW (a student holds that).
    |
    | ⛔ AND «PUBLISHED» IS OPEN TO EVERYBODY ONLY WHEN THE COURSE IS PUBLIC
    | (owner decision 2026-12-23). A private or hidden course is read by whoever
    | is enrolled in it and by its own staff — the branch below, the one a draft
    | takes. `EnrollmentController::enroll()` authorises on this ability, so it is
    | also what keeps a stranger from enrolling themselves in a private free one.
    */
    public function view(User $user, Course $course): Response
    {
        if ($course->isPublished()
            && ($course->visibility === CourseVisibility::Public->value
                || app(EnrollmentDirectory::class)->hasActiveEnrollment($user, (int) $course->getKey()))) {
            return Response::allow();
        }

        if (($workspaceCheck = $this->belongsToCurrentWorkspace($course))->denied()) {
            return $workspaceCheck;
        }

        /*
        | ⛔ A CONFINED ASSISTANT OPENS THE DRAFTS OF THEIR OWN COURSES ONLY.
        | `authors()` below is true for every non-student pivot role, so an
        | assistant confined to one course opened every draft in the workspace by
        | uuid while `update()` refused them the edit. Asked here, below the
        | published branch: a published course stays readable by anybody.
        */
        if (($scopeCheck = $this->withinAssistantScope($user, $course))->denied()) {
            return $scopeCheck;
        }

        /*
        | ⛔ **AN UNPUBLISHED COURSE IS FOR WHOEVER WRITES IT, NOT FOR WHOEVER MAY
        | LOOK.** This branch used to ask `COURSES_VIEW` — and the student role
        | holds it, so a student member of the workspace opened any DRAFT by uuid
        | at `GET /courses/{course}` and `/courses/{course}/sections`, the doors
        | `CourseController::index` stopped listing it on. Now: `COURSES_UPDATE`,
        | or the author — the pivot ROLE, never mere membership (docs/gotchas/
        | courses.md «THE AUTHOR IS THE PIVOT ROLE»), asked in the negative so an
        | unknown custom role falls toward refusal. `/learn/lessons/{uuid}` and
        | `IssuePlaybackGrant::mayWatch()` ask the same predicate.
        */
        if ($user->can(Permissions::COURSES_UPDATE) || $this->authors($user, $course)) {
            return Response::allow();
        }

        return Response::deny();
    }

    /** A non-student pivot role in the course's own workspace. */
    private function authors(User $user, Course $course): bool
    {
        return $user->workspaces()
            ->wherePivot('role', '!=', Roles::STUDENT)
            ->where('workspaces.id', $course->workspace_id)
            ->exists();
    }

    public function create(User $user): Response
    {
        return $user->can(Permissions::COURSES_CREATE)
            ? Response::allow()
            : Response::deny();
    }

    public function update(User $user, Course $course): Response
    {
        if (($workspaceCheck = $this->belongsToCurrentWorkspace($course))->denied()) {
            return $workspaceCheck;
        }

        if (($scopeCheck = $this->withinAssistantScope($user, $course))->denied()) {
            return $scopeCheck;
        }

        return $user->can(Permissions::COURSES_UPDATE)
            ? Response::allow()
            : Response::deny();
    }

    /**
     * Whether this course may be switched between public and private — the
     * teacher's decision alone (owner decision 2026-09-26).
     *
     * ⛔ ASKED BESIDE `update()`, NEVER INSTEAD OF IT: an assistant holding
     * `courses.update` still edits everything else on the course, and this is
     * the one field of it they may not move. {@see User::decidesCourseVisibilityIn()}
     */
    public function changeVisibility(User $user, Course $course): Response
    {
        if (($workspaceCheck = $this->belongsToCurrentWorkspace($course))->denied()) {
            return $workspaceCheck;
        }

        // «hidden» is the platform's own value, so only the platform takes it off.
        if ($course->visibility === CourseVisibility::Hidden->value && ! $user->is_super_admin) {
            return Response::deny('أخفت المنصة هذا الكورس. تواصل معنا لإظهاره.');
        }

        return $user->decidesCourseVisibilityIn((int) $course->workspace_id)
            ? Response::allow()
            : Response::deny(self::VISIBILITY_REFUSAL);
    }

    /**
     * Reading, renewing or switching off the course's join link — it lets people
     * INTO the course, so it is the teacher's call exactly like its visibility
     * (owner decision 2026-12-24), and a colleague's course is not theirs to open.
     */
    public function manageJoinLink(User $user, Course $course): Response
    {
        if (($workspaceCheck = $this->belongsToCurrentWorkspace($course))->denied()) {
            return $workspaceCheck;
        }

        if (($scopeCheck = $this->withinAssistantScope($user, $course))->denied()) {
            return $scopeCheck;
        }

        return $user->decidesCourseVisibilityIn((int) $course->workspace_id)
            ? Response::allow()
            : Response::deny(self::JOIN_LINK_REFUSAL);
    }

    /**
     * Choosing the course's «حصة تجريبية» (spec 040) — the lesson becomes
     * watchable by ANY visitor, so it is its own permission, not `lessons.manage`:
     * the teacher holds `courses.trial.choose` by default, and the owner ticks it
     * onto an assistant's role for a named person (owner decision 2026-10-09). A
     * confined assistant who holds it chooses for their OWN courses only. A super
     * admin passes through `Gate::before` — the /admin course screen uses this.
     */
    public function chooseTrialLesson(User $user, Course $course): Response
    {
        if (($workspaceCheck = $this->belongsToCurrentWorkspace($course))->denied()) {
            return $workspaceCheck;
        }

        if (($scopeCheck = $this->withinAssistantScope($user, $course))->denied()) {
            return $scopeCheck;
        }

        return $user->can(Permissions::COURSES_TRIAL_CHOOSE)
            ? Response::allow()
            : Response::deny(self::TRIAL_REFUSAL);
    }

    /**
     * The same decision at CREATION, where there is no course yet — asked about
     * the workspace the creator is in. A course created by someone who may not
     * decide is created public, the default (owner decision 2026-09-26).
     */
    public function chooseVisibility(User $user): Response
    {
        $workspaceId = app(WorkspaceContext::class)->id();

        return $workspaceId !== null && $user->decidesCourseVisibilityIn($workspaceId)
            ? Response::allow()
            : Response::deny(self::VISIBILITY_REFUSAL);
    }

    /**
     * Whether this course's PRICE may be moved — `is_free_enrollment`,
     * `price_minor`, `currency` — the teacher's decision alone (owner decision
     * 2026-09-30, on the visibility precedent).
     *
     * ⛔ ASKED BESIDE `update()`, NEVER INSTEAD OF IT, and only when one of the
     * three actually CHANGES: the edit screen echoes the currency and the free
     * flag on every save, and an assistant fixing a title must not be refused.
     * {@see User::decidesCoursePricingIn()}
     */
    public function changePricing(User $user, Course $course): Response
    {
        if (($workspaceCheck = $this->belongsToCurrentWorkspace($course))->denied()) {
            return $workspaceCheck;
        }

        return $user->decidesCoursePricingIn((int) $course->workspace_id)
            ? Response::allow()
            : Response::deny(self::PRICING_REFUSAL);
    }

    /**
     * The same decision at CREATION — asked only when the new course is not
     * born at the defaults (paid, price 0, the platform currency). An assistant
     * creates a course the teacher then prices.
     */
    public function choosePricing(User $user): Response
    {
        $workspaceId = app(WorkspaceContext::class)->id();

        return $workspaceId !== null && $user->decidesCoursePricingIn($workspaceId)
            ? Response::allow()
            : Response::deny(self::PRICING_REFUSAL);
    }

    public function delete(User $user, Course $course): Response
    {
        if (($workspaceCheck = $this->belongsToCurrentWorkspace($course))->denied()) {
            return $workspaceCheck;
        }

        // A confined assistant acts on their own courses only (security scan
        // 2026-10-10, F26) — the question `update` and `deleteLessons` already ask.
        if (($scopeCheck = $this->withinAssistantScope($user, $course))->denied()) {
            return $scopeCheck;
        }

        return $user->can(Permissions::COURSES_DELETE)
            ? Response::allow()
            : Response::deny();
    }

    public function publish(User $user, Course $course): Response
    {
        if (($workspaceCheck = $this->belongsToCurrentWorkspace($course))->denied()) {
            return $workspaceCheck;
        }

        // A confined assistant acts on their own courses only (security scan
        // 2026-10-10, F25) — the question `update` and `deleteLessons` already ask.
        if (($scopeCheck = $this->withinAssistantScope($user, $course))->denied()) {
            return $scopeCheck;
        }

        return $user->can(Permissions::COURSES_PUBLISH)
            ? Response::allow()
            : Response::deny();
    }

    public function manageLessons(User $user, Course $course): Response
    {
        if (($workspaceCheck = $this->belongsToCurrentWorkspace($course))->denied()) {
            return $workspaceCheck;
        }

        if (($scopeCheck = $this->withinAssistantScope($user, $course))->denied()) {
            return $scopeCheck;
        }

        return $user->can(Permissions::LESSONS_MANAGE)
            ? Response::allow()
            : Response::deny();
    }

    /**
     * Deleting a section, a chapter or a lesson of this course.
     *
     * ⛔ `lessons.delete` GUARDED NOTHING UNTIL 2026-09-30. The three delete
     * doors asked `manageLessons()` (`lessons.manage`), so the permission the
     * roles screen offers as «حذف الدروس» could be unticked with no effect —
     * and the default assistant, who holds `lessons.manage` and not
     * `lessons.delete`, deleted whole sections. The same workspace and
     * assistant-scope walls as `manageLessons()`, then the permission that
     * names the act.
     */
    public function deleteLessons(User $user, Course $course): Response
    {
        if (($workspaceCheck = $this->belongsToCurrentWorkspace($course))->denied()) {
            return $workspaceCheck;
        }

        if (($scopeCheck = $this->withinAssistantScope($user, $course))->denied()) {
            return $scopeCheck;
        }

        return $user->can(Permissions::LESSONS_DELETE)
            ? Response::allow()
            : Response::deny();
    }

    /**
     * Spec 010 · FR-005 — an assistant confined to a set of courses works on those.
     *
     * ⚠️ A SECOND QUESTION, ASKED BESIDE THE PERMISSION AND NEVER INSTEAD OF IT.
     * The permission answers «may this role ever edit content»; this answers «on
     * this course». It returns allow for everybody who is not an assistant here —
     * a teacher, an owner, a super admin — because none of them is confined by an
     * assignment, so the whole of it is a no-op on every workspace with no team.
     */
    /** Spec 043 — handing a course to another teacher is whoever runs the academy's. */
    public function transfer(User $user, Course $course): Response
    {
        if (($workspaceCheck = $this->belongsToCurrentWorkspace($course))->denied()) {
            return $workspaceCheck;
        }

        if (($scope = $this->withinAssistantScope($user, $course))->denied()) {
            return $scope;
        }

        return app(AssistantScopeDirectory::class)->actsForWholeAcademy($user, (int) $course->workspace_id)
            ? Response::allow()
            : Response::deny('نقل الكورس لمدرّس آخر من صلاحيات صاحب الأكاديمية.');
    }

    private function withinAssistantScope(User $user, Course $course): Response
    {
        return app(AssistantScopeDirectory::class)->mayActOnCourse(
            $user,
            (int) $course->workspace_id,
            (int) $course->getKey(),
        )
            ? Response::allow()
            : StaffScope::rowRefusal();
    }
}
