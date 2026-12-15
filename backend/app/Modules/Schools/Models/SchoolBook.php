<?php

declare(strict_types=1);

namespace App\Modules\Schools\Models;

use App\Models\BaseModel;
use App\Shared\Traits\HasUuid;
use Database\Factories\Modules\Schools\SchoolBookFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A PDF book of one school year, stored by the platform (spec 041 · FR-015).
 *
 * ⚠️ CONSTITUTION §I, KIND (ب) — PLATFORM REFERENCE DATA. No
 * `BelongsToWorkspace`. And deliberately NOT a `MediaAsset`: that model is
 * workspace-owned and its playback grant refuses anything that is not a lesson
 * (research R8).
 *
 * ⚠️ `file_path` IS HIDDEN, AND NEVER IN A PAYLOAD. The file is read through
 * `/books/{book}/file` after the policy, and a path in a response is a
 * description of the private disk.
 *
 * ⚠️ SC-007: only `StoreSchoolBook`, `ReplaceSchoolBookFile`, `DeleteSchoolBook`
 * and `PruneOrphanSchoolBookFiles` write `school-books/` or this column.
 *
 * @property int $id
 * @property string $uuid
 * @property int $school_id
 * @property int $school_year_id
 * @property int|null $school_year_track_id
 * @property int|null $subject_id
 * @property string $title
 * @property string $file_path
 * @property int $size_bytes
 * @property bool $is_active
 * @property int $sort_order
 * @property-read School $school
 */
class SchoolBook extends BaseModel
{
    /** @use HasFactory<SchoolBookFactory> */
    use HasFactory, HasUuid;

    protected $fillable = [
        'school_id',
        'school_year_id',
        'school_year_track_id',
        'subject_id',
        'title',
        'file_path',
        'size_bytes',
        'is_active',
        'sort_order',
    ];

    /** @var list<string> */
    protected $hidden = ['file_path'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'school_id' => 'integer',
            'school_year_id' => 'integer',
            'school_year_track_id' => 'integer',
            'subject_id' => 'integer',
            'size_bytes' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /** @return BelongsTo<School, $this> */
    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }
}
