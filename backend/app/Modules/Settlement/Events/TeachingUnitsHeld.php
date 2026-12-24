<?php

declare(strict_types=1);

namespace App\Modules\Settlement\Events;

use App\Modules\Settlement\Models\TeachingUnit;
use Illuminate\Foundation\Events\Dispatchable;

/** The first pay of a teacher's to wait for an officer; those that join it later are silent. */
class TeachingUnitsHeld
{
    use Dispatchable;

    public function __construct(public readonly TeachingUnit $unit) {}
}
