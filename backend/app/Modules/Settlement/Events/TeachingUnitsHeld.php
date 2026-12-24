<?php

declare(strict_types=1);

namespace App\Modules\Settlement\Events;

use App\Modules\Settlement\Models\TeachingUnit;
use Illuminate\Foundation\Events\Dispatchable;

/** A teacher's pay is waiting for an officer; at most once a day per teacher. */
class TeachingUnitsHeld
{
    use Dispatchable;

    public function __construct(public readonly TeachingUnit $unit) {}
}
