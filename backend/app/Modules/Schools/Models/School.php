<?php

declare(strict_types=1);

namespace App\Modules\Schools\Models;

use App\Models\BaseModel;
use App\Modules\Marketplace\Models\GradeLevel;
use App\Modules\Schools\Policies\SchoolPolicy;
use App\Shared\Traits\HasUuid;
use Database\Factories\Modules\Schools\SchoolFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Translatable\HasTranslations;

/**
 * A school students say they attend (spec 041).
 *
 * ⚠️ CONSTITUTION §I, KIND (ب) — PLATFORM REFERENCE DATA. No
 * `BelongsToWorkspace`, deliberately: there is one «الفرقان» for the product,
 * read by every student who studies there whoever teaches them. A workspace
 * column would give a student one school per teacher — the mirror-image defect
 * `PlatformReferenceAccessTest` checks for. The write door is
 * {@see SchoolPolicy} with the platform permission `schools.manage`.
 *
 * ⚠️ NEVER DELETED, ONLY HIDDEN. `student_profiles.school_id` names this row
 * with no foreign key; `is_active = false` takes it off the signup list and
 * leaves every linked student their shelf.
 *
 * @property int $id
 * @property string $uuid
 * @property string $name
 * @property string|null $slug
 * @property string $country
 * @property bool $is_active
 * @property int $sort_order
 * @property-read Collection<int, GradeLevel> $stages
 * @property-read Collection<int, SchoolLink> $links
 * @property-read Collection<int, SchoolBook> $books
 */
class School extends BaseModel
{
    /** @use HasFactory<SchoolFactory> */
    use HasFactory, HasTranslations, HasUuid;

    /** @var list<string> */
    public array $translatable = ['name'];

    protected $fillable = [
        'name',
        'slug',
        'country',
        'is_active',
        'sort_order',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * The broad stages this school serves.
     *
     * ⚠️ THROUGH {@see SchoolStage}, AND THAT IS WHAT KEEPS THE SIGNUP LIST TRUE.
     * `sync()` on this relation fires no `saved` on the school, so a flush hung
     * on the school alone would leave `/signup/schools` serving the old stages
     * until the TTL. The pivot class fires its own `saved`/`deleted` on every
     * attach and detach, and flushes there.
     *
     * @return BelongsToMany<GradeLevel, $this, SchoolStage>
     */
    public function stages(): BelongsToMany
    {
        return $this->belongsToMany(GradeLevel::class, 'school_stage')
            ->using(SchoolStage::class);
    }

    /** @return HasMany<SchoolLink, $this> */
    public function links(): HasMany
    {
        return $this->hasMany(SchoolLink::class);
    }

    /** @return HasMany<SchoolBook, $this> */
    public function books(): HasMany
    {
        return $this->hasMany(SchoolBook::class);
    }

    /**
     * «A school a student of this country and stage may pick».
     *
     * ⚠️ THIS IS THE ONE PREDICATE (FR-003, door = screen). The signup list is
     * built from it without the stage, and every door that accepts a
     * `school_uuid` asks it with the stage — the `SchoolYear::activelyOffered()`
     * rule: a door that accepts what the screen does not show is two answers to
     * one question. A hidden school or a retired stage drops out of both at once.
     *
     * @param  Builder<School>  $query
     * @return Builder<School>
     */
    public function scopeOfferedFor(Builder $query, string $country, string $stageSlug): Builder
    {
        return $query
            ->where('schools.is_active', true)
            ->where('schools.country', strtoupper($country))
            ->whereHas('stages', fn (Builder $stage) => $stage
                ->where('grade_levels.slug', $stageSlug)
                ->where('grade_levels.is_active', true));
    }
}
