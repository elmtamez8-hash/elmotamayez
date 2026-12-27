<?php

declare(strict_types=1);

namespace App\Filament\Resources\CourseResource\RelationManagers;

use App\Modules\Learning\Models\Cohort;
use App\Shared\Scopes\WorkspaceScope;
use BackedEnum;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;

/**
 * The course's groups, read-only: a group is made and archived on the teacher's
 * screens. Built here and unscoped for {@see ExamsRelationManager}'s two reasons.
 */
class CohortsRelationManager extends RelationManager
{
    private const STATUSES = [
        Cohort::OPEN => 'مفتوحة',
        Cohort::CLOSED => 'مغلقة',
        Cohort::ARCHIVED => 'مؤرشفة',
    ];

    protected static string $relationship = 'cohorts';

    protected static ?string $modelLabel = 'مجموعة';

    protected static ?string $pluralModelLabel = 'المجموعات';

    protected static ?string $title = 'المجموعات';

    protected static string|BackedEnum|null $icon = Heroicon::OutlinedUserGroup;

    /** @return HasMany<Cohort, Model> */
    public function getRelationship(): HasMany
    {
        return $this->getOwnerRecord()
            ->hasMany(Cohort::class, 'course_id')
            ->withoutGlobalScope(WorkspaceScope::class);
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return Auth::user()?->isSuperAdmin() ?? false;
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    /** @return list<TextColumn> what a list wider than one course adds */
    protected function courseColumns(): array
    {
        return [];
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withoutGlobalScope(WorkspaceScope::class))
            ->columns([
                TextColumn::make('name')->label('المجموعة')->searchable()->wrap()
                    ->description(fn (Cohort $record): ?string => $record->isIndividual() ? 'خاصة بطالب واحد' : null),
                ...$this->courseColumns(),
                TextColumn::make('status')->label('الحالة')->badge()
                    ->formatStateUsing(fn (string $state): string => self::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => $state === Cohort::OPEN ? 'success' : 'gray'),
                TextColumn::make('members_count')->label('الطلاب')->badge()->color('gray')->sortable()
                    ->formatStateUsing(fn (int $state, Cohort $record): string => $record->capacity === null
                        ? (string) $state
                        : $state.' من '.$record->capacity),
                TextColumn::make('created_at')->label('أُنشئت في')->dateTime('Y-m-d H:i')->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')->label('الحالة')->options(self::STATUSES),
                TernaryFilter::make('individual_for_user_id')->label('خاصة بطالب واحد')->nullable(),
            ]);
    }
}
