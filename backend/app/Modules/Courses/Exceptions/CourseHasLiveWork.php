<?php

declare(strict_types=1);

namespace App\Modules\Courses\Exceptions;

use DomainException;
use Illuminate\Http\JsonResponse;

/** Spec 043 — a course is not handed over while a lesson or a request still waits on its teacher. */
final class CourseHasLiveWork extends DomainException
{
    /** @param list<array{uuid: string, title: string, starts_at: string}> $sessions the nearest ones */
    public function __construct(
        public readonly array $sessions,
        public readonly int $sessionsCount,
        public readonly int $pendingRequests,
    ) {
        parent::__construct('لا يمكن نقل الكورس الآن: فيه حصص لم تنتهِ أو طلبات حصص لم يُردّ عليها.');
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => 'course_has_live_work',
            'sessions' => $this->sessions,
            'sessions_count' => $this->sessionsCount,
            'pending_requests' => $this->pendingRequests,
        ], 422);
    }
}
