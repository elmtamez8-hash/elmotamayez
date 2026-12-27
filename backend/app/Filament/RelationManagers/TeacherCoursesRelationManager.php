<?php

declare(strict_types=1);

namespace App\Filament\RelationManagers;

use App\Filament\Resources\WorkspaceResource\RelationManagers\CoursesRelationManager;
use App\Modules\Courses\Models\Course;
use App\Shared\Scopes\WorkspaceScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The courses THIS teacher teaches in their academy — an owner's list includes the
 * courses nobody is placed on ({@see Course::taughtByClause()}).
 *
 * Outside `Marketplace`, which must not name `Courses` and `Learning` for one screen.
 */
class TeacherCoursesRelationManager extends CoursesRelationManager
{
    /** @return HasMany<Course, Model> */
    public function getRelationship(): HasMany
    {
        $profile = $this->getOwnerRecord();

        return $profile
            ->hasMany(Course::class, 'workspace_id', 'workspace_id')
            ->withoutGlobalScope(WorkspaceScope::class)
            ->where(fn (Builder $query) => Course::taughtByClause($query, (int) $profile->getAttribute('user_id')));
    }

    protected function teacherColumns(): array
    {
        return [];
    }
}
