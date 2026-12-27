<?php

declare(strict_types=1);

namespace App\Filament\Resources\UserResource\RelationManagers;

use App\Filament\Resources\UserResource;
use App\Filament\Support\RecordLink;
use App\Modules\Identity\Models\ParentStudentRelation;
use App\Modules\Identity\Support\PlatformRole;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;

/** The same links from the guardian's side: their children. */
class WardsRelationManager extends GuardiansRelationManager
{
    protected static string $relationship = 'wardRelations';

    protected static ?string $title = 'الأبناء';

    protected static string|BackedEnum|null $icon = Heroicon::OutlinedAcademicCap;

    protected static PlatformRole $side = PlatformRole::Parent;

    /** @return list<TextColumn> */
    protected function personColumns(): array
    {
        return [
            // A child may have been added by name, before having an account.
            TextColumn::make('student_name')
                ->label('الطالب')
                ->formatStateUsing(fn (ParentStudentRelation $record): string => $record->student->name ?? $record->student_name)
                ->url(fn (ParentStudentRelation $record): ?string => RecordLink::to(UserResource::class, $record->student)),
            TextColumn::make('student.email')->label('البريد')->copyable()->placeholder('بلا حساب'),
        ];
    }

    protected function emptyText(): string
    {
        return 'لم يُربط هذا الحساب بأيّ طالب.';
    }
}
