<?php

declare(strict_types=1);

namespace App\Modules\Courses\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** A course was handed to another teacher; dispatched once the move has committed. */
class CourseTransferred
{
    use Dispatchable;

    public function __construct(
        public readonly int $courseId,
        public readonly int $workspaceId,
        public readonly int $teacherUserId,
        public readonly int $actorUserId,
        public readonly int $movedSessions,
        public readonly int $movedRequests,
    ) {}
}
