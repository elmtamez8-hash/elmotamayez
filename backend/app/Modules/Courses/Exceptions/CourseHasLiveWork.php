<?php

declare(strict_types=1);

namespace App\Modules\Courses\Exceptions;

use DomainException;
use Illuminate\Http\JsonResponse;

/** Spec 043 — a lesson that stops a course being handed over: one in progress, or one its new teacher is busy at. */
final class CourseHasLiveWork extends DomainException
{
    /** @param list<array{uuid: string, title: string, starts_at: string}> $sessions the nearest ones */
    public function __construct(
        string $why,
        public readonly array $sessions,
        public readonly int $sessionsCount,
    ) {
        parent::__construct($why);
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => 'course_has_live_work',
            'sessions' => $this->sessions,
            'sessions_count' => $this->sessionsCount,
        ], 422);
    }
}
