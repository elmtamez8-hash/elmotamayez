<?php

declare(strict_types=1);

namespace App\Filament\Resources\CourseResource\RelationManagers;

use App\Modules\Learning\Models\Cohort;
use App\Modules\LiveSessions\Enums\ClassSessionStatus;
use App\Modules\LiveSessions\Enums\ClassSessionType;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Shared\Scopes\WorkspaceScope;
use BackedEnum;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;

/**
 * The course's live sessions, read-only: scheduling and cancelling move seats and
 * credit, and live on the teacher's screens. Unscoped like {@see ExamsRelationManager},
 * and again for the teacher's profile, which is scoped too.
 */
class ClassSessionsRelationManager extends RelationManager
{
    protected static string $relationship = 'classSessions';

    protected static ?string $modelLabel = 'حصة';

    protected static ?string $pluralModelLabel = 'الحصص';

    protected static ?string $title = 'الحصص';

    protected static string|BackedEnum|null $icon = Heroicon::OutlinedVideoCamera;

    /** @var array<int, string>|null */
    private ?array $cohortNames = null;

    /** @return HasMany<ClassSession, Model> */
    public function getRelationship(): HasMany
    {
        return $this->getOwnerRecord()
            ->hasMany(ClassSession::class, 'course_id')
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

    /** `class_sessions.cohort_id` carries no relation; one read names them all. */
    private function cohortName(ClassSession $session): ?string
    {
        $this->cohortNames ??= Cohort::query()
            ->withoutGlobalScope(WorkspaceScope::class)
            ->where('course_id', $this->getOwnerRecord()->getKey())
            ->pluck('name', 'id')
            ->all();

        return $this->cohortNames[(int) $session->getAttribute('cohort_id')] ?? null;
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('starts_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->withoutGlobalScope(WorkspaceScope::class)
                ->with([
                    'teacherProfile' => fn ($profile) => $profile->withoutGlobalScope(WorkspaceScope::class),
                    'teacherProfile.user',
                ]))
            ->columns([
                TextColumn::make('title')->label('الحصة')->placeholder('—')->searchable()->wrap()
                    ->description(fn (ClassSession $record): ?string => $this->cohortName($record)),
                TextColumn::make('starts_at')->label('الموعد')->dateTime('Y-m-d H:i')->sortable()
                    ->description(fn (ClassSession $record): string => 'مدتها '.$record->duration_minutes.' دقيقة'),
                // The session's own teacher: after a transfer the delivered ones keep the first.
                TextColumn::make('teacher')->label('المدرّس')->placeholder('—')
                    ->state(fn (ClassSession $record): ?string => $record->teacherProfile?->user?->name),
                TextColumn::make('type')->label('النوع')->badge()->color('gray')
                    ->formatStateUsing(fn (ClassSessionType $state): string => $state->label()),
                TextColumn::make('status')->label('الحالة')->badge()
                    ->formatStateUsing(fn (ClassSessionStatus $state): string => $state->label())
                    ->color(fn (ClassSessionStatus $state): string => match ($state) {
                        ClassSessionStatus::Live => 'success',
                        ClassSessionStatus::Scheduled => 'info',
                        ClassSessionStatus::Cancelled => 'danger',
                        ClassSessionStatus::Interrupted, ClassSessionStatus::Suspended => 'warning',
                        ClassSessionStatus::Completed => 'gray',
                    }),
                TextColumn::make('seats_taken')->label('المقاعد المحجوزة')
                    ->formatStateUsing(fn (int $state, ClassSession $record): string => $state.' من '.$record->seats_total),
            ])
            ->filters([
                Filter::make('upcoming')->label('القادمة فقط')
                    ->query(fn (Builder $query): Builder => $query->where('starts_at', '>', now())),
                SelectFilter::make('status')->label('الحالة')
                    ->options(collect(ClassSessionStatus::cases())
                        ->mapWithKeys(fn (ClassSessionStatus $status): array => [$status->value => $status->label()])
                        ->all()),
            ]);
    }
}
