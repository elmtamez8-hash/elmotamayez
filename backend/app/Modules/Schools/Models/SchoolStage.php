<?php

declare(strict_types=1);

namespace App\Modules\Schools\Models;

use App\Modules\Marketplace\Support\MarketplaceCache;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * One stage of one school — the `school_stage` pivot (spec 041).
 *
 * Kind (ب), platform reference data, like its school: no workspace column.
 *
 * ⚠️ A CLASS AND NOT A BARE TABLE, FOR ITS EVENTS. `School::stages()->sync()`
 * fires nothing on the school, so the signup cache would keep offering a school
 * for a stage it no longer serves — and the door, which asks the live rows, would
 * refuse the very option on the screen. With `->using()` every attach saves this
 * pivot and every detach deletes it, and both flush (research A8).
 *
 * @property int $school_id
 * @property int $grade_level_id
 */
class SchoolStage extends Pivot
{
    protected $table = 'school_stage';

    public $timestamps = false;

    public $incrementing = false;

    protected static function booted(): void
    {
        static::saved(fn () => MarketplaceCache::flush());
        static::deleted(fn () => MarketplaceCache::flush());
    }
}
