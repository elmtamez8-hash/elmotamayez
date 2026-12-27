<?php

declare(strict_types=1);

namespace App\Filament\Resources\UserResource\RelationManagers;

use App\Filament\Resources\UserResource;
use App\Filament\Support\RecordLink;
use App\Models\User;
use App\Modules\Identity\Models\ParentStudentRelation;
use App\Modules\Identity\Support\PlatformRole;
use App\Modules\Identity\Support\RelationStatus;
use App\Modules\Identity\Support\RelationType;
use App\Shared\Support\GuardianPermission;
use BackedEnum;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * A student's guardians, read-only (owner decision 2026-12-27).
 *
 * ⚠️ NO CREATE, ACCEPT OR END BUTTON. A link opens a minor's record, and only the
 * party who did not ask may settle it — the administration included
 * ({@see ParentStudentRelation::decidableBy()}).
 */
class GuardiansRelationManager extends RelationManager
{
    protected static string $relationship = 'guardianRelations';

    protected static ?string $title = 'أولياء الأمر';

    protected static string|BackedEnum|null $icon = Heroicon::OutlinedUserGroup;

    /** Whose page draws the tab even while it is empty. */
    protected static PlatformRole $side = PlatformRole::Student;

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        /** @var User $ownerRecord */
        return (Auth::user()?->isSuperAdmin() ?? false)
            && ($ownerRecord->platform_role === static::$side
                || $ownerRecord->{static::$relationship}()->exists());
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['guardian', 'student']))
            ->emptyStateHeading('لا يوجد ربط')
            ->emptyStateDescription($this->emptyText())
            ->columns([
                ...$this->personColumns(),
                TextColumn::make('relation_type')
                    ->label('الصلة')
                    ->formatStateUsing(fn (string $state): string => RelationType::tryFrom($state)?->label() ?? $state),
                TextColumn::make('status')
                    ->label('الحالة')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => RelationStatus::tryFrom($state)?->label() ?? $state)
                    ->color(fn (string $state): string => match (RelationStatus::tryFrom($state)) {
                        RelationStatus::Active => 'success',
                        RelationStatus::Pending => 'warning',
                        default => 'gray',
                    })
                    ->description(fn (ParentStudentRelation $record): ?string => self::waitingOn($record)),
                TextColumn::make('permissions')
                    ->label('الصلاحيات')
                    ->formatStateUsing(fn (string $state): string => GuardianPermission::tryFrom($state)?->label() ?? $state)
                    ->listWithLineBreaks()
                    ->limitList(2)
                    ->expandableLimitedList()
                    ->placeholder('—'),
                TextColumn::make('created_at')->label('طُلب في')->date('Y-m-d'),
                TextColumn::make('accepted_at')->label('قُبل في')->date('Y-m-d')->placeholder('—'),
                TextColumn::make('revoked_at')->label('أُلغي في')->date('Y-m-d')->placeholder('—'),
            ]);
    }

    /** @return list<TextColumn> */
    protected function personColumns(): array
    {
        return [
            TextColumn::make('guardian.name')
                ->label('وليّ الأمر')
                ->placeholder('—')
                ->url(fn (ParentStudentRelation $record): ?string => RecordLink::to(UserResource::class, $record->guardian)),
            TextColumn::make('guardian.email')->label('البريد')->copyable()->placeholder('—'),
        ];
    }

    /** The address a minor typed at signup is the usual reason the list is still empty. */
    protected function emptyText(): string
    {
        /** @var User $student */
        $student = $this->getOwnerRecord();
        $contact = $student->studentProfile?->guardian_contact;

        return filled($contact)
            ? 'كتب الطالب عند التسجيل بيانات وليّ أمره: '.$contact.'. يظهر الربط هنا حين يسجّل وليّ الأمر بها ويؤكّدها.'
            : 'لم يُربط هذا الطالب بوليّ أمر.';
    }

    /** A pending link waits on whoever did not ask; with no known asker nobody can settle it. */
    private static function waitingOn(ParentStudentRelation $relation): ?string
    {
        return match (true) {
            $relation->status !== RelationStatus::Pending->value => null,
            $relation->requested_by_user_id === null => 'طلب قديم لا يُعرف من أرسله',
            (int) $relation->requested_by_user_id === (int) $relation->guardian_user_id => 'بانتظار الطالب',
            default => 'بانتظار وليّ الأمر',
        };
    }
}
