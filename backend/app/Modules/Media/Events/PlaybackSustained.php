<?php

declare(strict_types=1);

namespace App\Modules\Media\Events;

use App\Modules\Media\Actions\RecordPlayedRanges;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * One person has really played enough of one session recording.
 *
 * Fired by {@see RecordPlayedRanges} when their total crosses the threshold, and
 * AGAIN on later renewals while the session still says it is waiting: one lost
 * job must not cost a student their attendance. Every listener is therefore
 * idempotent, and the write it performs is conditional.
 *
 * Media says nothing about attendance: whoever cares about a kind of owner
 * claims it. Identifiers only, because the listener is queued.
 *
 * `occurredAt` is what a deadline is judged by — never the queue's clock. Null
 * on an event queued before 042, which measured page age and proves no watching.
 */
class PlaybackSustained
{
    use Dispatchable;

    public function __construct(
        public readonly int $mediaAssetId,
        public readonly int $userId,
        public readonly ?CarbonInterface $occurredAt = null,
    ) {}
}
