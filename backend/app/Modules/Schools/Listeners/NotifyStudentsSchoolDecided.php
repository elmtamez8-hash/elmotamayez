<?php

declare(strict_types=1);

namespace App\Modules\Schools\Listeners;

use App\Models\User;
use App\Modules\Notifications\Actions\DispatchNotification;
use App\Modules\Notifications\Data\NotificationRequest;
use App\Modules\Notifications\Support\NotificationType;
use App\Modules\Schools\Enums\SuggestionStatus;
use App\Modules\Schools\Events\SchoolSuggestionsDecided;

/**
 * Tells each student what became of the school they typed (spec 041 · FR-013).
 *
 * One notification per student the decision reached — the event already names
 * exactly those, so nobody whose pending row had gone is told about a school
 * that is no longer theirs. It points at «كتبي», where a linked student now
 * finds their shelf and a rejected one finds «اختر مدرستك» again.
 *
 * Synchronous, and dispatched after the decision's transaction returned: a
 * queued listener would buy nothing for a handful of rows and add a worker to
 * the path of a sentence the student is waiting for.
 *
 * `workspaceId` is null on purpose: a school is the student's across every
 * teacher, and the decision is the platform's (constitution §I, kind أ).
 */
class NotifyStudentsSchoolDecided
{
    public function __construct(
        private readonly DispatchNotification $dispatch,
    ) {}

    public function handle(SchoolSuggestionsDecided $event): void
    {
        if ($event->studentUserIds === []) {
            return;
        }

        $outcome = $this->outcome($event);

        User::query()
            ->whereIn('id', $event->studentUserIds)
            ->orderBy('id')
            ->get()
            ->each(fn (User $student) => $this->dispatch->handle(new NotificationRequest(
                recipient: $student,
                type: NotificationType::SchoolSuggestionDecided,
                variables: ['outcome' => $outcome],
                actionUrl: '/books',
            )));
    }

    /** Never empty: an empty variable drops the whole message. */
    private function outcome(SchoolSuggestionsDecided $event): string
    {
        $school = $event->schoolName ?? '';

        return match ($event->outcome) {
            SuggestionStatus::Approved => "أُضيفت مدرسة «{$school}» إلى القائمة وربطناك بها، فصارت كتبها في «كتبي».",
            SuggestionStatus::Merged => "وجدنا مدرستك في القائمة باسم «{$school}» وربطناك بها، فصارت كتبها في «كتبي».",
            SuggestionStatus::Rejected, SuggestionStatus::Pending => 'لم نُضِف المدرسة التي كتبتها إلى القائمة. اختر مدرستك من القائمة في «كتبي»، أو اكتب اسمها كاملاً من جديد.',
        };
    }
}
