<?php

declare(strict_types=1);

namespace App\Modules\Learning\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Courses\Models\Course;
use App\Modules\Learning\Actions\JoinCohort;
use App\Modules\Learning\Actions\JoinWaitlist;
use App\Modules\Learning\Actions\ReadCohortRoster;
use App\Modules\Learning\Actions\RequestTransfer;
use App\Modules\Learning\Actions\WithdrawTransferRequest;
use App\Modules\Learning\Http\Requests\JoinWaitlistRequest;
use App\Modules\Learning\Http\Resources\TransferRequestResource;
use App\Modules\Learning\Models\Cohort;
use App\Modules\Learning\Models\CohortMembership;
use App\Modules\Learning\Models\CohortTransferRequest;
use App\Modules\Learning\Support\CohortRefusal;
use App\Shared\Contracts\CohortDirectory;
use App\Shared\Contracts\EnrollmentDirectory;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The student's side of the group: what is on offer, and getting into one.
 *
 * ⚠️ NOT ONE ROUTE HERE RELIES ON THE WORKSPACE SCOPE. A student is a member of
 * no workspace, so `WorkspaceContext::id()` is null and `WorkspaceScope` adds no
 * condition at all — an implicit `{cohort}` binding resolves ANY teacher's group
 * on the platform. The guard on every one of these is the enrolment, asked
 * explicitly, and it is stricter than a workspace filter would have been.
 */
class CohortController extends Controller
{
    public function __construct(
        private readonly EnrollmentDirectory $enrollments,
        private readonly CohortDirectory $cohorts,
    ) {}

    /** The picker: what this course offers, and where the reader already stands. */
    public function index(Request $request, string $courseUuid): JsonResponse
    {
        $course = $this->courseByUuid($courseUuid);

        $user = $this->currentUser($request);
        $courseId = (int) $course->getKey();

        if (! $this->enrollments->hasActiveEnrollment($user, $courseId)) {
            abort(403, 'لست مسجَّلاً في هذا الكورس.');
        }

        /*
        | ⛔ THROUGH THE DIRECTORY, NOT THROUGH A QUERY WRITTEN HERE (٠٣٦ · T042).
        | «Which groups may this student be offered» is one question with a gate
        | on it now, and a controller spelling it out is the second spelling that
        | puts one answer on the screen and another at the door — the defect this
        | module has already paid for twice. The ownership filter, the archived
        | filter, the ordering and the schedule preview all moved with it.
        |
        | ⛔ AND AN UNLISTED GROUP IS ABSENT, NOT FLAGGED (owner decision
        | 2026-09-16), which REPLACES the rule this comment used to carry. It said
        | closed groups stay in the list so «لماذا لا أرى مجموعتي وزملائي فيها؟»
        | stays answerable — and that promise is kept by something else entirely:
        | the reader's OWN membership is read below by a separate query that never
        | passes through the gate, so a member keeps seeing their group whatever
        | the price does. Closed groups are still in the list; only the unpriced
        | ones are gone.
        */
        $cohorts = $this->cohorts->pickerCohortsFor($courseId);

        $membership = CohortMembership::query()
            ->withoutWorkspaceScope()
            ->where('student_user_id', $user->getKey())
            ->where('course_id', $courseId)
            ->whereNull('closed_at')
            ->with('cohort')
            ->first();

        /*
        | ⚠️ THE GROUPS THIS READER HAS LEFT (FR-046). The API has granted
        | permanent READ of an old group's thread since US4, and nothing in the
        | product linked to it — so a student who transferred lost every answer
        | they had been given, with the entitlement sitting unreachable behind a
        | uuid nobody showed them.
        |
        | Keyed by cohort rather than by row: rejoining writes a NEW membership
        | (the history is not rewritten), so a student who left and came back has
        | two closed rows for one thread. And the group they are in NOW is
        | excluded — it is `membership` above, and listing it twice would offer
        | the current thread as an archive of itself.
        */
        $currentCohortId = $membership?->cohort_id;

        $past = CohortMembership::query()
            ->withoutWorkspaceScope()
            ->where('student_user_id', $user->getKey())
            ->where('course_id', $courseId)
            ->whereNotNull('closed_at')
            ->when($currentCohortId !== null, fn ($query) => $query->where('cohort_id', '!=', $currentCohortId))
            ->with('cohort')
            ->orderByDesc('closed_at')
            ->get()
            ->unique('cohort_id')
            ->values();

        $pending = CohortTransferRequest::query()
            ->withoutWorkspaceScope()
            ->where('student_user_id', $user->getKey())
            ->where('course_id', $courseId)
            ->where('status', CohortTransferRequest::PENDING)
            ->with(['toCohort', 'fromCohort'])
            ->first();

        return response()->json([
            'membership' => $membership === null ? null : [
                'cohort_uuid' => $membership->cohort->uuid,
                'cohort_name' => $membership->cohort->name,
                'joined_at' => $membership->joined_at,
            ],
            'past_cohorts' => $past
                ->map(fn (CohortMembership $row): array => [
                    'uuid' => $row->cohort->uuid,
                    'name' => $row->cohort->name,
                    'left_at' => $row->closed_at,
                ])
                ->all(),
            'pending_request' => $pending === null ? null : TransferRequestResource::make($pending)->toArray($request),
            'cohorts' => $cohorts,
            /*
            | ⛔ ٠٣٦ · T118 · FR-019 — THE TRANSFER PICKER'S OWN READ, AND
            | WITHOUT IT FR-019 CANNOT BE IMPLEMENTED AT ALL. The switcher built
            | its destinations out of `cohorts` above and filtered those again on
            | `is_joinable` — and this spec narrowed BOTH: the picker list drops a
            | group no live price reaches, and `isJoinable()` now asks the price
            | too. So «open, has room, not on sale» — the exact destination
            | FR-019 asks to be MARKED — was deleted twice over before the screen
            | ever saw it.
            |
            | ⚠️ IT IS NOT A WIDENING OF THE PICKER. The picker answers «which
            | group may I JOIN», where an option that cannot succeed is worse than
            | no option; this answers «where may I ask to be MOVED», which an
            | officer decides — a request into an unpriced group is one somebody
            | can answer, and an absent option is a question nobody can ask.
            */
            'transfer_destinations' => $this->cohorts->transferDestinationsFor($courseId),
        ]);
    }

    /**
     * The classmates (FR-050) — a name, a face, a level, a rank and badges.
     *
     * ⚠️ THE DOOR IS `isCurrentMember`, AND IT DELIBERATELY DIFFERS FROM THE
     * THREAD'S. The group's chat admits whoever was EVER a member, because
     * FR-046 grants that archive for ever — it is a record of what was said while
     * they were there. This is a LIVE list of who is in the group today, and no
     * requirement gives somebody who left continuing sight of it. Unifying the
     * two doors "for consistency" would widen this one silently.
     *
     * ⚠️ AND THERE IS NO TEACHER BRANCH HERE. `/manage/cohorts/{cohort}/members`
     * is the teacher's list and carries what a teacher may see; a second entrance
     * to a second answer is the two-spellings defect this module has already
     * fixed twice.
     */
    public function roster(Request $request, string $cohortUuid, ReadCohortRoster $action): JsonResponse
    {
        $cohort = $this->cohortByUuid($cohortUuid);

        $reader = $this->currentUser($request);

        // The place outlives the subscription, so that a renewal finds it; the names do not.
        if (! $this->cohorts->isCurrentMember($reader, (int) $cohort->getKey())
            || ! $this->enrollments->hasActiveEnrollment($reader, (int) $cohort->course_id)) {
            abort(403, 'هذه القائمة لأعضاء المجموعة.');
        }

        // `members`, not `data` — the payload is a roll, and the contract names it.
        return response()->json(['members' => $action->handle($cohort)]);
    }

    /**
     * التسجيلُ في دَورِ كورسٍ مكتمل (٠٣٤ · FR-026 · FR-027).
     *
     * ⚠️ **ولا تسجيلَ في الكورسِ شرطاً هنا، بخلافِ كلِّ مسارٍ آخرَ في هذا
     * الملفّ.** الدَّورُ هو ما يفعلُه من **لا** يستطيعُ التسجيل: اشتراطُ تسجيلٍ
     * قائمٍ يجعلُه صفّاً لا يدخلُه إلّا من لا يحتاجُه.
     *
     * ⚠️ **والجوابُ بلا موضع** (FR-027): رقمٌ يُرسَلُ يُقرَأُ حجزاً، والدَّورُ لا
     * يحجزُ مقعداً ولا يَعِدُ به — والشاشةُ تقولُ ذلك بالنصّ.
     *
     * ⛔ **والكورسُ يُحَلُّ باليدِ لا بالربطِ الضمنيّ، وهذا قيسٌ على الإنتاجِ لا احتياط.**
     * الربطُ الضمنيُّ يَمُرُّ من `WorkspaceScope`، و`WorkspaceContext::id()` يرجعُ
     * إلى `users.last_workspace_id` **للطالبِ كذلك** — وهو مختومٌ لكلِّ من أُضيفَ
     * يوماً إلى مساحةِ عمل (`addWorkspaceMember` · `AcceptInvitation` · البذور). فطالبٌ
     * مختومٌ على مساحةٍ يضغطُ «سجّلني في الدَّور» على كورسِ مدرّسٍ آخرَ
     * يُجابُ ـ٤٠٤ عن كورسٍ قائمٍ يراهُ أمامَهُ على الصفحة. قِيسَ على الإنتاجِ
     * ٢٠٢٦-٠٩-١٤ بمتصفّحٍ حقيقيّ: `POST /api/v1/courses/{uuid}/waitlist` ← `404`.
     *
     * ⚠️ **وهو عينُ ما وُجِدَ وصُلِّحَ في ٠٣٢ · T023** لصفحةِ الكورسِ العامّة،
     * فـ`ReadPublicCourse` يحملُ العلاجَ نفسَه. و`publiclyListed()` **يُسقِطُ النطاقَ بنفسِه**
     * منذُ ٢٠٢٦-٠٩-٠٣ (التجاوُزُ المُعلَنُ في وثيقةِ السِّمة)، فلا تجاوُزَ ثانياً هنا. وهو الشرطُ
     * نفسُهُ الذي تُقرَأُ بهِ الصفحةُ التي تحملُ الزرّ — والبابُ يسألُ ما تسألُهُ
     * الشاشة، وإلّا فهُما إملاءانِ لسؤالٍ واحد. وبلا توسيعٍ: النطاقُ لا يملِكُ
     * إلّا حذفَ صفوفٍ تستوفي ذلك الشرطَ أصلاً.
     */
    public function joinWaitlist(JoinWaitlistRequest $request, string $courseUuid, JoinWaitlist $action): JsonResponse
    {
        $course = Course::query()
            ->publiclyListed()
            ->where('uuid', $courseUuid)
            ->firstOrFail();

        try {
            $entry = $action->handle(
                $this->currentUser($request),
                $course,
                $request->string('student_uuid')->value() ?: null,
            );
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'uuid' => $entry->uuid,
            'joined_at' => $entry->created_at,
        ], 201);
    }

    public function join(Request $request, string $cohortUuid, JoinCohort $action): JsonResponse
    {
        $cohort = $this->cohortByUuid($cohortUuid);

        try {
            $membership = $action->handle($cohort, $this->currentUser($request));
        } catch (CohortRefusal $refusal) {
            return $this->refusal($refusal);
        }

        return response()->json([
            'cohort_uuid' => $cohort->uuid,
            'joined_at' => $membership->joined_at,
        ], 201);
    }

    public function requestTransfer(Request $request, string $cohortUuid, RequestTransfer $action): JsonResponse
    {
        $cohort = $this->cohortByUuid($cohortUuid);

        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        try {
            $transfer = $action->handle($cohort, $this->currentUser($request), $validated['reason'] ?? null);
        } catch (CohortRefusal $refusal) {
            return $this->refusal($refusal);
        }

        return response()->json(
            TransferRequestResource::make($transfer->load(['toCohort', 'fromCohort'])),
            201,
        );
    }

    public function withdraw(Request $request, string $transferRequestUuid, WithdrawTransferRequest $action): JsonResponse
    {
        $transferRequest = CohortTransferRequest::query()
            ->withoutWorkspaceScope()->where('uuid', $transferRequestUuid)->firstOrFail();

        // The ownership test is the whole guard — a student holds no workspace
        // role, so a permission check here would deny the person the row is.
        $this->authorize('withdraw', $transferRequest);

        try {
            $action->handle($transferRequest, $this->currentUser($request));
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'تم سحب الطلب.']);
    }

    /**
     * ⚠️ THE CODE TRAVELS BESIDE THE SENTENCE. The screen switches on the code —
     * «اكتملت» greys one card while «already_member» sends the reader to the
     * transfer form — and asserting on Arabic prose would mean the wording can
     * never be improved again.
     */
    private function refusal(CohortRefusal $refusal): JsonResponse
    {
        return response()->json([
            'message' => $refusal->getMessage(),
            'code' => $refusal->refusalCode,
        ], $refusal->status);
    }

    /*
    | ⛔ **حالّانِ باليدِ، لأنّ الربطَ الضمنيَّ يمرُّ من `WorkspaceScope`** —
    | و`users.last_workspace_id` مختومٌ لكلِّ طالبٍ أُضيفَ يوماً إلى مساحةِ عمل،
    | فيُجابُ ٤٠٤ عن مجموعةٍ أو كورسٍ قائمٍ يخصُّه. قِيسَ على الإنتاجِ من بابِ
    | الدَّور (٢٠٢٦-٠٩-١٤)، وهذه بقيّةُ العائلة.
    |
    | ⚠️ **ولا توسيعَ**: الحُرّاسُ هنا كلُّهم مِلكيّةٌ أو عضويّةٌ أو تسجيل، وكلُّها
    | تُسأَلُ عبرَ `EnrollmentDirectory`/`CohortDirectory` — وهما يُعلِنانِ تجاوزَ
    | النطاقِ في استعلامَيهما أصلاً، أي أنّ الحارسَ كانَ يعملُ والبابُ وحدَه
    | مُغلَق.
    */
    private function courseByUuid(string $uuid): Course
    {
        return Course::query()->withoutWorkspaceScope()->where('uuid', $uuid)->firstOrFail();
    }

    private function cohortByUuid(string $uuid): Cohort
    {
        return Cohort::query()->withoutWorkspaceScope()->where('uuid', $uuid)->firstOrFail();
    }
}
