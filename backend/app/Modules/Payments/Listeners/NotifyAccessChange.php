<?php

declare(strict_types=1);

namespace App\Modules\Payments\Listeners;

use App\Models\User;
use App\Modules\Courses\Models\Course;
use App\Modules\Notifications\Actions\DispatchNotification;
use App\Modules\Notifications\Data\NotificationRequest;
use App\Modules\Notifications\Support\NotificationType;
use App\Modules\Payments\Events\AccessRestored;
use App\Modules\Payments\Events\AccessWithheld;
use App\Modules\Payments\Models\CreditBalance;
use App\Modules\Payments\Support\CreditAccounts;
use App\Shared\Contracts\AccountStanding;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Told they are blocked, and told when they are not.
 *
 * One listener for both events rather than two, because the pair is a single
 * fact stated twice: the predicate flipped. Split across two files, the second
 * one written is the one that forgets the guardian, and a family learns about
 * the block and never about the lift.
 *
 * Both types are MANDATORY (FR-035). A preference that could hide either would
 * leave someone locked out with no way to find out why, and then let back in
 * without knowing they may return — which is not a notification setting, it is a
 * person unable to use what they paid for.
 *
 * The restore needs no action of its own. Withholding is derived, so the student
 * is already unblocked on their next attempt; this exists so they do not have to
 * discover it by being refused one more time (FR-033).
 */
class NotifyAccessChange implements ShouldQueue
{
    public function __construct(
        private readonly DispatchNotification $notifications,
        private readonly AccountStanding $standing,
        private readonly CreditAccounts $accounts,
    ) {}

    public function handleWithheld(AccessWithheld $event): void
    {
        $this->notify($event->balance, NotificationType::AccessWithheld);
    }

    public function handleRestored(AccessRestored $event): void
    {
        $this->notify($event->balance, NotificationType::AccessRestored);
    }

    private function notify(CreditBalance $balance, NotificationType $type): void
    {
        $student = User::query()->find($balance->student_user_id);

        if ($student === null) {
            return;
        }

        /*
        | ⚠️ THE COURSE IS READ WITHOUT THE WORKSPACE SCOPE, AND `$balance->course`
        | WAS A 500 WAITING FOR THE RIGHT APPROVER.
        |
        | A relation query runs the RELATED model's global scope, so this resolved
        | to `null` — and reading `->title` off it is a fatal — whenever the
        | context in force was not the balance's own workspace. Nothing reached it
        | while approvals came from inside the workspace; spec 024 makes a platform
        | officer standing anywhere the ordinary approver, and the throw lands
        | AFTER the transaction committed: credits minted, an error page returned,
        | and no notification sent. The workspace is already known here — it is
        | passed to the notification below — so it is never inferred from ambient
        | context again.
        */
        $course = Course::query()->withoutWorkspaceScope()->find($balance->course_id);

        if ($course === null) {
            return;
        }

        $variables = ['course' => (string) $course->title];

        // Each template declares exactly the variables its body reads, and a
        // missing one refuses the render rather than printing a gap (FR-037). So
        // the two bodies take different keys and this is not a shared payload
        // with an unused half.
        if ($type === NotificationType::AccessWithheld) {
            /*
            | ⛔ **مشترِكٌ لا يُحجَبُ أصلاً، وكانَ يُقالُ له «تحتاج ٠ حصة».**
            |
            | `BalanceAnnouncer` يقرّرُ **هل** يقعُ الإشعارُ من الختمِ
            | (`WithholdingReader`)، وهو لا يسألُ عن الاشتراكاتِ قطّ — بينما
            | `AccountStanding` يُعفي المشترِكَ منذُ ٠١١ · FR-026. فالمشترِكُ
            | برصيدٍ سالبٍ يُعلَنُ محجوباً ثمّ يُقرَأُ رقمُه صفراً: «رفضٌ لا
            | يطلبُ شيئاً»، وهو ما يرفضُه `EloquentAccountStanding` بنصِّه.
            |
            | فالحكمُ والرقمُ يُقرآنِ من مشيةٍ واحدة، ولا إشعارَ بلا حكم — وهذا
            | أصحُّ من إعادةِ الرقمِ القديم: الصوابُ ألّا يصلَ المشترِكَ إشعارُ
            | حجبٍ من الأساس.
            */
            $money = $this->standing->refusalFor($student, (int) $balance->course_id);

            if (! $money['withheld']) {
                return;
            }

            $variables['credits_needed'] = (string) $money['credits_needed'];
        } else {
            $variables['credits'] = (string) max(0, $this->accounts->creditsFor($student, (int) $balance->course_id)->ownedFor(null));
        }

        $this->notifications->handle(new NotificationRequest(
            recipient: $student,
            type: $type,
            variables: $variables,
            actionUrl: '/billing',
            subject: $student,
            workspaceId: (int) $balance->workspace_id,
        ));
    }
}
