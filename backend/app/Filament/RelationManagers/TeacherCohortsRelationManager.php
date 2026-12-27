<?php

declare(strict_types=1);

namespace App\Filament\RelationManagers;

use App\Filament\Resources\CourseResource;
use App\Filament\Resources\CourseResource\RelationManagers\CohortsRelationManager;
use App\Filament\Support\RecordLink;
use App\Modules\Courses\Models\Course;
use App\Modules\Learning\Models\Cohort;
use App\Shared\Scopes\WorkspaceScope;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** The groups of every course in {@see TeacherCoursesRelationManager}. */
class TeacherCohortsRelationManager extends CohortsRelationManager
{
    /** @return HasMany<Cohort, Model> */
    public function getRelationship(): HasMany
    {
        $profile = $this->getOwnerRecord();

        return $profile
            ->hasMany(Cohort::class, 'workspace_id', 'workspace_id')
            ->withoutGlobalScope(WorkspaceScope::class)
            ->whereIn('course_id', Course::query()
                ->withoutGlobalScope(WorkspaceScope::class)
                ->where(fn (Builder $query) => Course::taughtByClause($query, (int) $profile->getAttribute('user_id')))
                ->select('courses.id'));
    }

    protected function courseColumns(): array
    {
        return [
            TextColumn::make('course.title')->label('الكورس')->wrap()
                ->url(fn (Cohort $record): ?string => RecordLink::to(CourseResource::class, $record->course)),
        ];
    }

    public function table(Table $table): Table
    {
        return parent::table($table)->modifyQueryUsing(fn (Builder $query): Builder => $query
            ->with(['course' => fn ($course) => $course->withoutGlobalScope(WorkspaceScope::class)]));
    }
}
