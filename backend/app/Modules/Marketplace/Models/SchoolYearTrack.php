<?php

declare(strict_types=1);

namespace App\Modules\Marketplace\Models;

use App\Models\BaseModel;
use App\Modules\Marketplace\Policies\SchoolYearTrackPolicy;
use App\Shared\Traits\HasUuid;
use Database\Factories\Modules\Marketplace\SchoolYearTrackFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Translatable\HasTranslations;

/**
 * A track inside one school year — «علمي» / «أدبي» (spec 041 · FR-023ب).
 *
 * Platform reference data, like {@see SchoolYear}: no workspace column at all
 * (constitution §I, kind ب). The write door is {@see SchoolYearTrackPolicy}
 * with the platform permission `schools.manage`, and the read door is public
 * because the signup form needs the list before there is an account.
 *
 * ⚠️ NEVER DELETED. `student_profiles.school_year_track_id`, `school_links` and
 * `school_books` name this row with no foreign key behind them; `is_active`
 * retires a track instead.
 *
 * @property int $id
 * @property string $uuid
 * @property int $school_year_id
 * @property string $name
 * @property string $slug
 * @property bool $is_active
 * @property int $sort_order
 * @property-read SchoolYear $schoolYear
 */
class SchoolYearTrack extends BaseModel
{
    /** @use HasFactory<SchoolYearTrackFactory> */
    use HasFactory, HasTranslations, HasUuid;

    /** @var list<string> */
    public array $translatable = ['name'];

    /**
     * Complete, `school_year_id` included: mass assignment discards a
     * non-fillable key in silence, and a track with no year is a NOT NULL
     * violation at best (`SchoolYear`'s own docblock records the trap).
     */
    protected $fillable = [
        'school_year_id',
        'name',
        'slug',
        'is_active',
        'sort_order',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'school_year_id' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /** @return BelongsTo<SchoolYear, $this> */
    public function schoolYear(): BelongsTo
    {
        return $this->belongsTo(SchoolYear::class);
    }
}
