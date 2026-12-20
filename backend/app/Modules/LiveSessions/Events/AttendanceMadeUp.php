<?php

declare(strict_types=1);

namespace App\Modules\LiveSessions\Events;

use App\Modules\LiveSessions\Models\Attendance;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An absence was lifted by the recording or the session's file (spec 042).
 *
 * Not `AttendanceOverridden`: that one says a PERSON changed the mark, and the
 * points listen to it.
 */
class AttendanceMadeUp
{
    use Dispatchable;

    public function __construct(public readonly Attendance $attendance) {}
}
