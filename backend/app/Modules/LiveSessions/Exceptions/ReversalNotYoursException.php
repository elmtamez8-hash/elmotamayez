<?php

declare(strict_types=1);

namespace App\Modules\LiveSessions\Exceptions;

use DomainException;

/**
 * An excuse that would take an hour out of ANOTHER teacher's pay.
 *
 * Accepting an excuse after the seat was charged gives the student the credit
 * back and reverses the teacher's unit. A workspace owner holds the elevated
 * permission that unlocks it, so before this an owner could take a co-teacher's
 * paid hours away — no window, no two-factor — while the platform's own
 * correction asks for both. The pay belongs to the session's teacher: they may
 * give their own hour back, the platform may correct anyone's, nobody else.
 *
 * A type rather than a sentence so the controller answers it with its own code.
 */
class ReversalNotYoursException extends DomainException {}
