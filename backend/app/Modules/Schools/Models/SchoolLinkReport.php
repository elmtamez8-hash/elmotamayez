<?php

declare(strict_types=1);

namespace App\Modules\Schools\Models;

use App\Models\BaseModel;
use App\Models\User;
use Carbon\CarbonInterface;
use Database\Factories\Modules\Schools\SchoolLinkReportFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * «اللينك مش شغال» — one reader's report on one link (spec 041 · FR-018).
 *
 * ⚠️ CONSTITUTION §I, KIND (أ) — THE REPORTER'S OWN ROW. No
 * `BelongsToWorkspace`. Platform-owned: the reviewer is the platform, holding
 * `schools.manage`.
 *
 * ⚠️ NO `HasUuid`, AND THE TABLE HAS NO `uuid` COLUMN (research A8). Reports
 * are written with `insertOrIgnore` against `school_link_reports_open_unique`,
 * which boots no model — a uuid there would be stored as `''` on MySQL and
 * collide every later report. `created_at` is passed explicitly for the same
 * reason.
 *
 * @property int $id
 * @property int $school_link_id
 * @property int $reporter_user_id
 * @property int|null $open_key
 * @property CarbonInterface|null $resolved_at
 * @property int|null $resolved_by_user_id
 * @property-read SchoolLink $link
 * @property-read User $reporter
 */
class SchoolLinkReport extends BaseModel
{
    /** @use HasFactory<SchoolLinkReportFactory> */
    use HasFactory;

    /** `1` while open; NULL once resolved, so a resolved report never blocks a new one. */
    public const OPEN = 1;

    protected $fillable = [
        'school_link_id',
        'reporter_user_id',
        'open_key',
        'resolved_at',
        'resolved_by_user_id',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'school_link_id' => 'integer',
            'reporter_user_id' => 'integer',
            'open_key' => 'integer',
            'resolved_at' => 'datetime',
            'resolved_by_user_id' => 'integer',
        ];
    }

    /** @return BelongsTo<SchoolLink, $this> */
    public function link(): BelongsTo
    {
        return $this->belongsTo(SchoolLink::class, 'school_link_id');
    }

    /** @return BelongsTo<User, $this> */
    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_user_id');
    }
}
