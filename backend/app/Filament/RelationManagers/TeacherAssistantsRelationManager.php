<?php

declare(strict_types=1);

namespace App\Filament\RelationManagers;

use App\Filament\Resources\UserResource;
use App\Filament\Support\RecordLink;
use App\Modules\Community\Models\AssistantAssignment;
use App\Shared\Scopes\WorkspaceScope;
use BackedEnum;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;

/** The assistants working for this teacher now, read-only; a revoked one is not listed. */
class TeacherAssistantsRelationManager extends RelationManager
{
    protected static string $relationship = 'assistantAssignments';

    protected static ?string $modelLabel = 'مساعد';

    protected static ?string $pluralModelLabel = 'المساعدون';

    protected static ?string $title = 'المساعدون';

    protected static string|BackedEnum|null $icon = Heroicon::OutlinedUsers;

    /** @return HasMany<AssistantAssignment, Model> */
    public function getRelationship(): HasMany
    {
        $profile = $this->getOwnerRecord();

        return $profile
            ->hasMany(AssistantAssignment::class, 'workspace_id', 'workspace_id')
            ->withoutGlobalScope(WorkspaceScope::class)
            ->where('teacher_user_id', $profile->getAttribute('user_id'))
            ->whereNull('revoked_at');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return Auth::user()?->isSuperAdmin() ?? false;
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->withoutGlobalScope(WorkspaceScope::class)
                ->with([
                    'assistant',
                    'scopes' => fn ($scopes) => $scopes->withoutGlobalScope(WorkspaceScope::class),
                    'scopes.course' => fn ($course) => $course->withoutGlobalScope(WorkspaceScope::class),
                ]))
            ->columns([
                TextColumn::make('assistant.name')->label('الاسم')->placeholder('—'),
                TextColumn::make('assistant.email')->label('البريد')->placeholder('—')
                    ->url(fn (AssistantAssignment $record): ?string => RecordLink::to(UserResource::class, $record->assistant)),
                // No scope row means every course of the teacher's, never none. A row on a
                // course that moved to a colleague is kept and opens nothing.
                TextColumn::make('reach')->label('الكورسات المسموحة')->wrap()
                    ->state(fn (AssistantAssignment $record): string => $record->scopes->isEmpty()
                        ? 'كل كورسات المدرّس'
                        : ($record->scopes->pluck('course')
                            ->where('teacher_user_id', $record->getAttribute('teacher_user_id'))
                            ->pluck('title')->implode('، ') ?: 'لا كورس متاح الآن')),
                TextColumn::make('created_at')->label('أُضيف في')->dateTime('Y-m-d')->sortable(),
            ]);
    }
}
