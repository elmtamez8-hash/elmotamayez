<?php

declare(strict_types=1);

namespace App\Shared\Support;

/**
 * One teacher's part of one student's term in an academy where several teach:
 * the courses the student takes with them. Whatever names no course belongs to
 * its calendar's teacher (a private hour) or to the owner (everything else).
 */
final readonly class TeacherSlice
{
    /** @param list<int> $courseIds */
    public function __construct(
        public int $teacherId,
        public array $courseIds,
        public bool $isOwner,
    ) {}
}
