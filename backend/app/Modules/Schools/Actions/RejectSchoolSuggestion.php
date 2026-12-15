<?php

declare(strict_types=1);

namespace App\Modules\Schools\Actions;

use App\Models\User;
use App\Modules\Schools\Enums\SuggestionStatus;
use App\Modules\Schools\Events\SchoolSuggestionsDecided;
use App\Modules\Schools\Support\SuggestionGroups;
use App\Shared\Actions\Action;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * «رفض» — not a school, or not a fit name (spec 041 · US3-4).
 *
 * Nobody is linked. The group is closed, and its students — the ones whose
 * pending rows the claim took — are told (FR-013): their pending row is gone,
 * so `/auth/me` stops answering «تحت المراجعة» and «اختر مدرستك» comes back.
 *
 * The reason is optional (FR-010 «يكتب سبب لو حب») and is the reviewer's
 * record; the student's notification does not quote it, because a reason
 * written about a name («كلام غير لائق») is not a sentence to send its author.
 */
class RejectSchoolSuggestion extends Action
{
    /** @param  list<int>  $suggestionIds  the group, as {@see SuggestionGroups::pendingIdsOf()} read it */
    public function handle(User $reviewer, array $suggestionIds, ?string $reason = null): void
    {
        SuggestionGroups::authorize($reviewer);

        $reason = $reason === null ? null : trim($reason);
        $reason = $reason === '' ? null : $reason;

        if ($reason !== null && mb_strlen($reason) > 500) {
            throw new DomainException('سبب الرفض ٥٠٠ حرف على الأكثر.');
        }

        $students = DB::transaction(function () use ($reviewer, $suggestionIds, $reason): array {
            $group = SuggestionGroups::groupOf($suggestionIds);

            return SuggestionGroups::claim($group['ids'], SuggestionStatus::Rejected, $reviewer, null, $reason);
        });

        SchoolSuggestionsDecided::dispatch(SuggestionStatus::Rejected, $students, null);
    }
}
