<?php

declare(strict_types=1);

namespace App\Modules\LiveSessions\Events;

use App\Modules\LiveSessions\Models\ClassSession;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * The teacher moved a session people hold seats in, by editing it.
 *
 * Not fired when the move answers a reschedule request:
 * {@see SessionRescheduleDecided} carries that news to the same people.
 *
 * The old start travels because the row already holds the new one, and the seat
 * holders because the move itself may have released some of them.
 */
class SessionMoved
{
    use Dispatchable, SerializesModels;

    /** @param list<int> $seatHolderIds */
    public function __construct(
        public readonly ClassSession $session,
        public readonly CarbonImmutable $previousStart,
        public readonly array $seatHolderIds,
    ) {}
}
