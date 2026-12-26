<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Filament\Resources\WorkspaceResource;
use App\Modules\Courses\Models\Course;
use Closure;
use Filament\Tables\Columns\TextColumn;

/**
 * «المدرّس» of a course, with its academy under it. The academy's name alone said
 * nothing once several teachers share one (spec 043), least of all after a transfer.
 *
 * The rule is `Course::teacherUser()`'s — the stored teacher, else the owner — read
 * off `self::EAGER` so a list pays no query per row.
 */
final class CourseTeacherColumn
{
    /** Relations of the course the list must load. */
    public const EAGER = ['teacher', 'workspace.owner'];

    public static function name(?Course $course): ?string
    {
        return $course === null ? null : ($course->teacher ?? $course->workspace?->owner)?->name;
    }

    /** @param  Closure(mixed): ?Course  $course */
    public static function make(Closure $course): TextColumn
    {
        return TextColumn::make('course_teacher')
            ->label('المدرّس')
            ->state(fn ($record): ?string => self::name($course($record)))
            ->description(fn ($record): ?string => $course($record)?->workspace?->name)
            ->placeholder('—')
            ->url(fn ($record): ?string => RecordLink::to(WorkspaceResource::class, $course($record)?->workspace));
    }
}
