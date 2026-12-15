<?php

declare(strict_types=1);

namespace App\Modules\Schools\Models;

use App\Models\BaseModel;
use App\Models\User;
use App\Modules\Schools\Enums\SuggestionStatus;
use App\Shared\Traits\HasUuid;
use Carbon\CarbonInterface;
use Database\Factories\Modules\Schools\SchoolSuggestionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A school a student typed because it was not listed (spec 041 · FR-009).
 *
 * ⚠️ CONSTITUTION §I, KIND (أ) — THE STUDENT'S OWN DATA. No
 * `BelongsToWorkspace`: a student has one school across every teacher, and the
 * guard is ownership of the row plus the platform reviewer's `schools.manage`.
 * A teacher never reads it (FR-021).
 *
 * ⚠️ ONE PENDING ROW PER STUDENT IS THE UNIQUE `pending_student_user_id`,
 * filled while pending and NULLed by the decision (FR-012). A decision is
 * final, and every decision is a conditional UPDATE on `status = pending` so
 * two reviewers cannot both decide one group (research A7).
 *
 * @property int $id
 * @property string $uuid
 * @property int $student_user_id
 * @property string $name
 * @property string $normalized_name
 * @property string $country
 * @property string $stage_slug
 * @property SuggestionStatus $status
 * @property int|null $pending_student_user_id
 * @property int|null $school_id
 * @property string|null $reason
 * @property int|null $decided_by_user_id
 * @property CarbonInterface|null $decided_at
 * @property-read User $student
 * @property-read School|null $school
 */
class SchoolSuggestion extends BaseModel
{
    /** @use HasFactory<SchoolSuggestionFactory> */
    use HasFactory, HasUuid;

    protected $fillable = [
        'student_user_id',
        'name',
        'normalized_name',
        'country',
        'stage_slug',
        'status',
        'pending_student_user_id',
        'school_id',
        'reason',
        'decided_by_user_id',
        'decided_at',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'student_user_id' => 'integer',
            'pending_student_user_id' => 'integer',
            'school_id' => 'integer',
            'decided_by_user_id' => 'integer',
            'status' => SuggestionStatus::class,
            'decided_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_user_id');
    }

    /** @return BelongsTo<School, $this> */
    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }
}
