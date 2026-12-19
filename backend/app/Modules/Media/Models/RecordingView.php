<?php

declare(strict_types=1);

namespace App\Modules\Media\Models;

use App\Models\BaseModel;
use Carbon\CarbonInterface;

/**
 * What one person has really played of one session recording (spec 042).
 *
 * A bridge entity, the `PlaybackGrant` rule: it carries `workspace_id` for
 * context and has NO `BelongsToWorkspace`, because it is written from a
 * student's playback renewal, where the current workspace is null or is some
 * other teacher's. The guard is the (file, person) pair every reader names.
 *
 * @property list<array{0: int, 1: int}> $ranges
 * @property int $covered_seconds
 * @property CarbonInterface|null $budget_from
 */
class RecordingView extends BaseModel
{
    protected $fillable = [
        'workspace_id',
        'media_asset_id',
        'user_id',
        'ranges',
        'covered_seconds',
        'budget_from',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'ranges' => 'array',
            'covered_seconds' => 'integer',
            'budget_from' => 'datetime',
        ];
    }
}
