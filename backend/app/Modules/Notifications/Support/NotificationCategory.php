<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Support;

use Tests\Feature\Notifications\NotificationCategoryTest;

/**
 * The handful of subjects a person's feed is actually about.
 *
 * ⚠️ FORTY-EIGHT TYPES IS NOT A FILTER, IT IS A SECOND LIST TO READ. The types
 * exist for producers and for the preferences screen, where naming each one is
 * the point; a reader looking at sixty-four unread rows wants «which of these is
 * about my money and which about my lessons», and the answer is six or seven
 * words, not forty-eight.
 *
 * ⚠️ THE MAP RUNS CATEGORY → TYPES, IN ONE DIRECTION ONLY, AND THAT IS THE WHOLE
 * SAFETY OF IT. Written the other way — `match ($type)` returning a category — a
 * type added tomorrow and forgotten here throws `UnhandledMatchError` the moment
 * somebody receives one, and the notification centre 500s for exactly the person
 * it was sent to. This way an unclassified type is simply absent from the tabs
 * and still present in «الكل»: the reader keeps their message, and
 * {@see NotificationCategoryTest} fails the build
 * so it does not stay unclassified.
 *
 * ⚠️ AND THE STUDENT'S MONEY IS NOT THE TEACHER'S PAY. `Balance` and
 * `Settlement` are separate categories rather than one «financial» tab, the same
 * line spec 006 draws between the two contexts: what a student owes and what a
 * teacher is owed share no key, no query and no screen anywhere else in this
 * product, and merging them here would be one tab meaning two things depending
 * on who is reading it.
 */
enum NotificationCategory: string
{
    case Study = 'study';

    case Sessions = 'sessions';

    case Achievements = 'achievements';

    case Messages = 'messages';

    case Balance = 'balance';

    case Settlement = 'settlement';

    case Account = 'account';

    public function label(): string
    {
        return match ($this) {
            self::Study => 'الدراسة',
            self::Sessions => 'الحصص والمواعيد',
            self::Achievements => 'الشهادات والإنجازات',
            self::Messages => 'الرسائل والإعلانات',
            self::Balance => 'الرصيد والمدفوعات',
            self::Settlement => 'الأجر والتسوية',
            self::Account => 'الحساب والخصوصيّة',
        };
    }

    /**
     * The types this subject covers.
     *
     * @return list<NotificationType>
     */
    public function types(): array
    {
        return match ($this) {
            self::Study => [
                NotificationType::EnrollmentCreated,
                NotificationType::ExamResult,
                NotificationType::ExamPendingGrading,
                NotificationType::AcademicWarning,
                NotificationType::AssignmentSubmitted,
                NotificationType::AssignmentGraded,
                NotificationType::PeriodicReviewPublished,
                NotificationType::QuestionImportReady,
                NotificationType::QuestionImportFailed,
                /*
                 * Spec 032. Filed under «الدراسة» rather than «الحساب»: what the
                 * teacher is being told is that a LESSON in their course does not
                 * play, which is a content task on the same footing as an import
                 * that failed — not a fact about their account.
                 */
                NotificationType::LessonLinkReported,
                /*
                 * Spec 041. «الدراسة», not «الحساب»: the student's school is what
                 * decides which BOOKS they see, and the message points at «كتبي».
                 */
                NotificationType::SchoolSuggestionDecided,
            ],
            self::Sessions => [
                /*
                 * Spec 027. The mirror of `SubscriptionActivated` above and
                 * deliberately in a DIFFERENT tab: this one names a lesson and
                 * asks the student to find another seat, which is a question
                 * about the timetable rather than about the purchase.
                 */
                NotificationType::SubscriptionSeatUnavailable,
                // The timetable again: lessons a lifted freeze gave back.
                NotificationType::SessionSeatReopened,
                NotificationType::AppointmentReminder,
                NotificationType::AttendanceAlert,
                NotificationType::SessionReport,
                NotificationType::SessionCancelled,
                NotificationType::SessionRecordingFailed,
                NotificationType::SessionRecordingUnavailable,
                // 021. A group IS a timetable — the picker shows nothing but
                // session times — so a transfer belongs beside the sessions it
                // moves, not under «الدراسة».
                NotificationType::CohortTransferRequested,
                NotificationType::CohortTransferApproved,
                NotificationType::CohortTransferRejected,
                // ٠٣٤. الإسنادُ الإداريُّ ينقلُ جدولَ الطالبِ كما ينقلُه طلبُ
                // الانتقال، وإسقاطُ الطلبِ نصفُ الخبرِ الآخر — فهما حيثُ
                // إخوتُهما الثلاثةُ فوقَهما، للسببِ نفسِه.
                NotificationType::CohortAssigned,
                NotificationType::CourseTeacherChanged,
                NotificationType::CourseReceived,
                NotificationType::CohortTransferRequestDropped,
                // ٠٣٤ · FR-029. الدعوةُ من الدَّورِ خبرٌ عن مقعدٍ في مجموعة،
                // فهي حيثُ إخوتُها.
                NotificationType::WaitlistInvited,
                // 049. A postponement is a question about the timetable from
                // the first message to the last.
                NotificationType::SessionRescheduleRequested,
                NotificationType::SessionRescheduled,
                NotificationType::SessionRescheduleRejected,
                NotificationType::SessionRescheduleExpired,
                /*
                | ⚠️ 023, AND CI IS WHAT FOUND THEM UNFILED. This map runs
                | CATEGORY → TYPES, so an unclassified type cannot crash
                | anything: it is simply absent from every tab and still present
                | in «الكل». That is the safe direction and also the silent one —
                | the same silence that left spec 011's own type unfiled from the
                | day it shipped until somebody happened to read a red build.
                |
                | Filed under «الحصص والمواعيد» rather than «الدراسة» because all
                | four are about ONE HOUR at one time: the ask, the two answers,
                | and the deadline running out. What the student does with the
                | hour is study; what these say is when it is.
                */
                NotificationType::PrivateSessionRequested,
                NotificationType::PrivateSessionAccepted,
                NotificationType::PrivateSessionRejected,
                NotificationType::PrivateSessionExpired,
                NotificationType::PrivateSessionCancelledByStudent,
                /*
                | ⚠️ ADDED 2026-08-30, AND IT HAD BEEN UNFILED SINCE SPEC 011
                | SHIPPED IT (a588a97) — `NotificationCategoryTest` red on `main`
                | for the whole intervening period, doing exactly the job it was
                | written for while nobody read it. Found while shipping spec 012's
                | push channel, and classified on the owner's decision.
                |
                | Filed here rather than under «الرسائل والإعلانات» because the
                | report is about teaching that happened — the recipient scanning
                | this tab is asking about their lessons, and a periodic summary of
                | them is an answer to that question and not a message somebody
                | sent.
                */
                NotificationType::ScheduledReport,
            ],
            self::Achievements => [
                NotificationType::CertificateIssued,
                NotificationType::CertificateRegenerated,
                NotificationType::LevelUp,
                NotificationType::BadgeAwarded,
                NotificationType::RewardRedeemed,
            ],
            self::Messages => [
                NotificationType::Announcement,
                NotificationType::AnnouncementUrgent,
                NotificationType::ChatMessage,
                NotificationType::TeacherOffboardingNotice,
            ],
            self::Balance => [
                NotificationType::PaymentConfirmed,
                NotificationType::PaymentFailed,
                NotificationType::PaymentReversed,
                NotificationType::ReceiptApproved,
                NotificationType::ReceiptRejected,
                NotificationType::OrderLapsed,
                NotificationType::ReceiptAwaitingReview,
                NotificationType::DeliveryReviewPending,
                NotificationType::HeldPayPending,
                NotificationType::CreditBalanceLow,
                NotificationType::CreditBalanceCritical,
                NotificationType::CreditBalanceDormant,
                NotificationType::AccessWithheld,
                NotificationType::AccessRestored,
                /*
                 * Spec 011 · the store. Filed under the student's MONEY rather
                 * than under «achievements» or a tab of its own: both are facts
                 * about a purchase — where the parcel got to, and money that is
                 * owed back — and the person scanning this tab is the person
                 * asking what they paid for and what happened to it.
                 *
                 * ⚠️ AND NEVER UNDER `Settlement`. That tab is the TEACHER's pay,
                 * and spec 006 draws the line between the two through the whole
                 * product; one tab meaning two things depending on who opened it
                 * is what `it keeps what a student owes apart from what a teacher
                 * is owed` refuses.
                 */
                NotificationType::ShipmentStatusChanged,
                NotificationType::StorePurchaseUnavailable,
                /*
                 * Spec 011 · US4. A subscription running out is a fact about
                 * what the student is PAYING for and about to stop having, which
                 * is the question this tab answers — and never under
                 * `Settlement`, which is the teacher's pay.
                 */
                NotificationType::SubscriptionExpiring,
                /*
                 * Spec 027. Activating a subscription is a fact about a
                 * PURCHASE — what was bought, for how long, and what it opens —
                 * so it belongs beside the expiry notice that closes the same
                 * story, not under `Sessions`, whose tab answers «what is on my
                 * timetable today».
                 */
                NotificationType::SubscriptionActivated,
                /*
                 * 036. The second shape of the same purchase: hours rather
                 * than a window. It writes no subscription row at all, so
                 * nothing above it covers it -- and it is still the answer
                 * to «what did I buy and what does it open», which is what
                 * this tab is.
                 */
                NotificationType::SessionPlanActivated,
                // The correction of the activation above: the same purchase, new dates.
                NotificationType::SubscriptionRedated,
            ],
            self::Settlement => [
                NotificationType::SettlementRateApproved,
                NotificationType::SettlementRateRejected,
                NotificationType::SettlementPeriodClosed,
                NotificationType::TeacherPayoutIssued,
                /*
                | ٠٣٤ · FR-019 — **تحتَ مالِ المدرّسِ لا تحتَ رصيدِ الطالب**،
                | وهذا هو الخطُّ الذي يحرسُه اختبارُ هذا الملفِّ نفسُه. الباقةُ
                | تُباعُ باسمِ المدرّسِ بسعرٍ لم يضعْه، فهي خبرٌ عمّا سيُقبَضُ
                | له — ولا يقرؤُها طالبٌ إطلاقاً.
                */
                NotificationType::PlanCreatedForYou,
                /*
                 * ٠٣٦ — قرارُ المنصّةِ في طلبِ تعديلِ باقة. خبرٌ عمّا يُباعُ
                 * باسمِ المدرّسِ وبأيِّ ثمن، فهو حيثُ أخوه فوقَه — ولا يقرؤه
                 * طالبٌ إطلاقاً.
                 */
                NotificationType::PlanChangeApproved,
                NotificationType::PlanChangeRejected,
            ],
            self::Account => [
                NotificationType::SecurityAlert,
                NotificationType::TeacherApplicationApproved,
                NotificationType::TeacherApplicationRejected,
                NotificationType::TeacherApplicationChangesRequested,
                NotificationType::GuardianConsentRequired,
                NotificationType::GuardianConsentConflict,
                // Spec 030. `NotificationCategoryTest` asserts every type is filed
                // exactly once — the map runs category → types, so an unclassified
                // type does not crash the feed, it silently stops being filterable.
                NotificationType::GuardianLinkRequested,
                NotificationType::GuardianLinkDecided,
                NotificationType::WorkspaceMemberJoined,
                NotificationType::DataOwnershipTransferred,
                NotificationType::DataRequestCreated,
                NotificationType::DataRequestCompleted,
            ],
        };
    }

    /**
     * The same list as the wire values the `type` column holds.
     *
     * @return list<string>
     */
    public function typeValues(): array
    {
        return array_map(static fn (NotificationType $type): string => $type->value, $this->types());
    }

    /**
     * Which category a stored type belongs to, or null when nobody classified it.
     *
     * ⚠️ NULLABLE ON PURPOSE, AND BUILT BY WALKING THE MAP ABOVE RATHER THAN BY A
     * SECOND `match`. Two hand-written directions is two lists that disagree at
     * the first type anybody adds — and the disagreement is silent, because each
     * one is individually well-formed.
     *
     * @return array<string, self> keyed by the type's wire value
     */
    public static function byType(): array
    {
        $map = [];

        foreach (self::cases() as $category) {
            foreach ($category->typeValues() as $value) {
                $map[$value] = $category;
            }
        }

        return $map;
    }
}
