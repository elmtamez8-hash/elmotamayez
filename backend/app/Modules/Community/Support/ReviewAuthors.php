<?php

declare(strict_types=1);

namespace App\Modules\Community\Support;

use App\Models\User;
use App\Modules\Community\Models\AssistantAssignment;
use App\Shared\Contracts\AssistantScopeDirectory;

/**
 * Whose periodic reviews a staff member works on: one teacher and their assistants
 * write together, and a colleague who shares the student keeps their own (spec 043).
 */
final class ReviewAuthors
{
    /** @return list<int>|null null = every author (whoever runs the whole academy) */
    public static function for(User $reader, int $workspaceId): ?array
    {
        $directory = app(AssistantScopeDirectory::class);

        if ($directory->actsForWholeAcademy($reader, $workspaceId)) {
            return null;
        }

        $teacher = $directory->linkedTeacherOf($reader, $workspaceId) ?? (int) $reader->getKey();

        return array_values(array_unique([
            (int) $reader->getKey(),
            $teacher,
            ...AssistantAssignment::query()
                ->withoutWorkspaceScope()
                ->where('workspace_id', $workspaceId)
                ->where('teacher_user_id', $teacher)
                ->pluck('assistant_user_id')
                ->map(static fn ($id): int => (int) $id)
                ->all(),
        ]));
    }
}
