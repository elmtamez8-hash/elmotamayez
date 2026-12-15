<?php

declare(strict_types=1);

namespace App\Modules\Schools\Actions;

use App\Models\User;
use App\Modules\Schools\Models\SchoolLink;
use App\Modules\Schools\Models\SchoolLinkReport;
use App\Modules\Schools\Support\BookShelf;
use App\Shared\Actions\Action;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * «اللينك مش شغال» — a reader reports a link on their own shelf (spec 041 ·
 * FR-018 · T032).
 *
 * ⚠️ THE SHELF IS ASKED HERE, NOT ONLY AT THE CONTROLLER: a link that is not on
 * the reader's shelf is refused by the Action every caller shares, and refused
 * as «not found» (research A11) — a 403 would confirm the uuid is a link.
 *
 * ⚠️ ONE OPEN REPORT PER READER PER LINK, KEPT BY THE ENGINE. `insertOrIgnore`
 * against `school_link_reports_open_unique`: a double tap is two inserts and one
 * row, with no read-then-write between them. It boots no model, which is why
 * the table has no uuid and both timestamps are passed here (`database.md`).
 */
class ReportBrokenLink extends Action
{
    public function __construct(private readonly BookShelf $shelf) {}

    /**
     * @return bool true when this call opened the report, false when the reader
     *              already had one open on this link
     */
    public function handle(User $reader, ?SchoolLink $link): bool
    {
        if ($link === null || ! $this->shelf->showsLink($reader, $link)) {
            throw new NotFoundHttpException;
        }

        $now = now();

        $inserted = DB::table('school_link_reports')->insertOrIgnore([
            'school_link_id' => $link->getKey(),
            'reporter_user_id' => $reader->getKey(),
            'open_key' => SchoolLinkReport::OPEN,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $inserted === 1;
    }
}
