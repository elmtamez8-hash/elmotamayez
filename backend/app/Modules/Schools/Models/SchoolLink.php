<?php

declare(strict_types=1);

namespace App\Modules\Schools\Models;

use App\Models\BaseModel;
use App\Modules\Schools\Enums\LinkShows;
use App\Shared\Traits\HasUuid;
use Database\Factories\Modules\Schools\SchoolLinkFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An external folder or file a school's students open (spec 041 · FR-014).
 *
 * ⚠️ CONSTITUTION §I, KIND (ب) — PLATFORM REFERENCE DATA. No
 * `BelongsToWorkspace`: a school's links are the same for every student there,
 * whoever teaches them. Written only through `SaveSchoolLink` with
 * `schools.manage`. `school_id` NULL is a general link for every student of
 * `country` (FR-016).
 *
 * @property int $id
 * @property string $uuid
 * @property int|null $school_id
 * @property string $country
 * @property int|null $grade_level_id
 * @property int|null $school_year_id
 * @property int|null $school_year_track_id
 * @property string|null $title
 * @property string $original_url
 * @property string|null $resolved_url
 * @property LinkShows $shows
 * @property int $sort_order
 * @property string|null $seed_key
 * @property-read School|null $school
 */
class SchoolLink extends BaseModel
{
    /** @use HasFactory<SchoolLinkFactory> */
    use HasFactory, HasUuid;

    protected $fillable = [
        'school_id',
        'country',
        'grade_level_id',
        'school_year_id',
        'school_year_track_id',
        'title',
        'original_url',
        'resolved_url',
        'shows',
        'sort_order',
        'seed_key',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'school_id' => 'integer',
            'grade_level_id' => 'integer',
            'school_year_id' => 'integer',
            'school_year_track_id' => 'integer',
            'shows' => LinkShows::class,
            'sort_order' => 'integer',
        ];
    }

    /** @return BelongsTo<School, $this> */
    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    /** @return HasMany<SchoolLinkReport, $this> */
    public function reports(): HasMany
    {
        return $this->hasMany(SchoolLinkReport::class);
    }

    /**
     * The url a reader is sent to — the original unless an admin chose the
     * resolved one AND there is one (FR-014أ).
     *
     * ⚠️ THE ONLY PLACE THIS IS DECIDED. A payload that reads either column
     * directly is a second answer the next admin switch does not reach.
     */
    public function url(): string
    {
        if ($this->shows === LinkShows::Resolved && $this->resolved_url !== null && $this->resolved_url !== '') {
            return $this->resolved_url;
        }

        return $this->original_url;
    }
}
