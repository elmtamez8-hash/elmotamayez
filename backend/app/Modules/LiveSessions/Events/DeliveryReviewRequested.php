<?php

declare(strict_types=1);

namespace App\Modules\LiveSessions\Events;

use App\Modules\LiveSessions\Models\ClassSession;
use Illuminate\Foundation\Events\Dispatchable;

/** A lesson was held for a platform decision. Fired once, by whoever held it. */
class DeliveryReviewRequested
{
    use Dispatchable;

    public function __construct(public readonly ClassSession $session) {}
}
