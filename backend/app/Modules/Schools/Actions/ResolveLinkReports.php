<?php

declare(strict_types=1);

namespace App\Modules\Schools\Actions;

use App\Models\User;
use App\Modules\Schools\Models\SchoolLink;
use App\Modules\Schools\Models\SchoolLinkReport;
use App\Shared\Actions\Action;
use Illuminate\Support\Facades\Gate;

/**
 * «تم الحل» — close every open «اللينك مش شغال» report on one link (spec 041 ·
 * FR-018).
 *
 * One UPDATE over the open rows. `open_key` goes to NULL, which is what lets
 * the same reader report the link again later: the unique index
 * `(school_link_id, reporter_user_id, open_key)` does not bite on NULL.
 *
 * The permission is asked again here: the row button is one caller of several.
 */
class ResolveLinkReports extends Action
{
    /** @return int the number of reports closed */
    public function handle(User $actor, SchoolLink $link): int
    {
        Gate::forUser($actor)->authorize('update', $link);

        return SchoolLinkReport::query()
            ->where('school_link_id', $link->getKey())
            ->where('open_key', SchoolLinkReport::OPEN)
            ->update([
                'open_key' => null,
                'resolved_at' => now(),
                'resolved_by_user_id' => $actor->getKey(),
                'updated_at' => now(),
            ]);
    }
}
