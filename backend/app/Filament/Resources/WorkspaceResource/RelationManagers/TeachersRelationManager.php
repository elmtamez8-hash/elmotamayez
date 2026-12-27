<?php

declare(strict_types=1);

namespace App\Filament\Resources\WorkspaceResource\RelationManagers;

use App\Filament\Resources\UserResource;
use App\Filament\Support\RecordLink;
use App\Models\User;
use App\Modules\Courses\Models\Course;
use App\Modules\Marketplace\Filament\Resources\TeacherProfileResource;
use App\Modules\Tenancy\Support\Roles;
use App\Shared\Scopes\WorkspaceScope;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Expression;

/**
 * Who teaches in the academy (`TeachingMembers`' roles: the owner and the
 * teachers), each with their courses and assistants. A row opens the teacher's
 * page, where the courses, the groups and the assistants are lists.
 */
class TeachersRelationManager extends MembersRelationManager
{
    protected static ?string $modelLabel = 'مدرّس';

    protected static ?string $pluralModelLabel = 'المدرّسون';

    protected static ?string $title = 'المدرّسون';

    protected static string|BackedEnum|null $icon = Heroicon::OutlinedAcademicCap;

    /**
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    protected function scopeMembers(Builder $query): Builder
    {
        $workspaceId = $this->getOwnerRecord()->getKey();

        return $query
            ->whereIn('workspace_members.role', [Roles::TENANT_OWNER, Roles::TEACHER])
            // `teacher_profiles` is scoped, and one person has one profile.
            ->with(['teacherProfile' => fn ($profile) => $profile
                ->withoutGlobalScope(WorkspaceScope::class)
                ->where('workspace_id', $workspaceId)])
            ->addSelect(['taught_courses_count' => Course::query()
                ->withoutGlobalScope(WorkspaceScope::class)
                ->selectRaw('count(*)')
                ->where('courses.workspace_id', $workspaceId)
                ->where(fn (Builder $courses) => Course::taughtByClause($courses, new Expression('users.id')))]);
    }

    protected function extraColumns(): array
    {
        return [
            TextColumn::make('teacherProfile.approval_status')->label('الاعتماد')->badge()
                ->placeholder('لم يقدّم طلبه')
                ->formatStateUsing(fn (string $state): string => TeacherProfileResource::approvalLabel($state))
                ->color(fn (string $state): string => TeacherProfileResource::approvalColor($state)),
            TextColumn::make('taught_courses_count')->label('الكورسات')->badge()->color('gray'),
            TextColumn::make('assistants')->label('المساعدون')->placeholder('—')->wrap()
                ->state(fn (User $record): string => $this->assignments()
                    ->where('teacher_user_id', $record->getKey())
                    ->map(fn ($assignment): ?string => $assignment->assistant?->name)
                    ->filter()
                    ->implode('، ')),
        ];
    }

    public function table(Table $table): Table
    {
        return parent::table($table)
            ->recordUrl(fn (User $record): ?string => RecordLink::to(TeacherProfileResource::class, $record->teacherProfile)
                ?? RecordLink::to(UserResource::class, $record));
    }
}
